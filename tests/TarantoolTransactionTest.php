<?php

declare(strict_types=1);

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Schema\Schema;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;

class TransactionItem extends Model
{
    protected $table = 'transaction_items';

    protected $primaryKey = 'id';

    public $incrementing = false;

    public $timestamps = false;

    public array $schema = ['id', 'name', 'value'];

    protected $casts = [
        'id' => 'integer',
        'name' => 'string',
        'value' => 'string',
    ];
}

beforeEach(function () {
    Schema::dropIfExists('transaction_items');

    Schema::create('transaction_items', function (Blueprint $table) {
        $table->engine = 'vinyl';
        $table->id('id');
        $table->string('name');
        $table->string('value')->nullable();
    });

    TransactionItem::create(['id' => 1, 'name' => 'item-a', 'value' => 'old']);
});

afterEach(function () {
    try {
        $conn = Capsule::connection();
        while ($conn->transactionLevel() > 0) {
            $conn->rollBack();
        }
    } catch (\Throwable $e) {
    }

    Schema::dropIfExists('transaction_items');
});

function getTransactionItemValue(int $id = 1): ?string
{
    $item = TransactionItem::where(['id' => $id])->first();

    return $item ? $item['value'] : null;
}

test('beginTransaction and commit persist', function () {
    $conn = Capsule::connection();

    $conn->beginTransaction();
    expect($conn->transactionLevel())->toBe(1);

    TransactionItem::where(['id' => 1])->update(['value' => 'new']);

    $conn->commit();
    expect($conn->transactionLevel())->toBe(0);

    expect(getTransactionItemValue())->toBe('new');
});

test('beginTransaction and rollBack discard', function () {
    $conn = Capsule::connection();

    $conn->beginTransaction();
    TransactionItem::where(['id' => 1])->update(['value' => 'new']);
    $conn->rollBack();

    expect($conn->transactionLevel())->toBe(0);
    expect(getTransactionItemValue())->toBe('old');
});

test('connection transaction commits on success', function () {
    $conn = Capsule::connection();

    $result = $conn->transaction(function () {
        TransactionItem::where(['id' => 1])->update(['value' => 'new']);

        return 'ok';
    });

    expect($result)->toBe('ok');
    expect($conn->transactionLevel())->toBe(0);
    expect(getTransactionItemValue())->toBe('new');
});

test('connection transaction rolls back on exception', function () {
    $conn = Capsule::connection();

    try {
        $conn->transaction(function () {
            TransactionItem::where(['id' => 1])->update(['value' => 'new']);

            throw new \RuntimeException('fail');
        });
    } catch (\RuntimeException $e) {
        expect($e->getMessage())->toBe('fail');
    }

    expect($conn->transactionLevel())->toBe(0);
    expect(getTransactionItemValue())->toBe('old');
});

test('nested transaction only commits on outer commit', function () {
    $conn = Capsule::connection();

    $conn->beginTransaction();
    TransactionItem::where(['id' => 1])->update(['value' => 'first']);

    $conn->beginTransaction();
    TransactionItem::where(['id' => 1])->update(['value' => 'second']);
    $conn->commit();

    expect($conn->transactionLevel())->toBe(1);

    $conn->commit();
    expect($conn->transactionLevel())->toBe(0);
    expect(getTransactionItemValue())->toBe('second');
});

test('nested transaction rolls back on outer rollBack', function () {
    $conn = Capsule::connection();

    $conn->beginTransaction();
    TransactionItem::where(['id' => 1])->update(['value' => 'first']);

    $conn->beginTransaction();
    TransactionItem::where(['id' => 1])->update(['value' => 'second']);
    $conn->commit();

    $conn->rollBack();

    expect($conn->transactionLevel())->toBe(0);
    expect(getTransactionItemValue())->toBe('old');
});

test('transaction closure updates value', function () {
    $conn = Capsule::connection();

    $conn->transaction(function () {
        $item = TransactionItem::where(['id' => 1])->first();
        expect($item['value'])->toBe('old');

        TransactionItem::where(['id' => 1])->update(['value' => 'new']);
    });

    expect(getTransactionItemValue())->toBe('new');
});

test('transaction closure rolls back on error', function () {
    $conn = Capsule::connection();

    try {
        $conn->transaction(function () {
            TransactionItem::where(['id' => 1])->update(['value' => 'new']);

            throw new \RuntimeException('not allowed');
        });
    } catch (\RuntimeException $e) {
    }

    expect(getTransactionItemValue())->toBe('old');
});

test('DB::transaction forwards to the default connection', function () {
    $origApp = Facade::getFacadeApplication();

    $capsule = new Capsule;
    $capsule->getDatabaseManager()->extend('tarantool', fn () => Capsule::connection());
    $capsule->addConnection(['driver' => 'tarantool', 'database' => 'app'], 'tarantool');
    $capsule->getDatabaseManager()->setDefaultConnection('tarantool');

    $container = new Container;
    $container->instance('db', $capsule->getDatabaseManager());
    Facade::setFacadeApplication($container);
    Facade::clearResolvedInstances();

    try {
        // DB::transaction() has no connection name, so it must land
        // on the same default connection Capsule::connection() returns.
        expect(DB::connection())->toBe(Capsule::connection());

        $result = DB::transaction(function () {
            TransactionItem::where(['id' => 1])->update(['value' => 'new']);

            expect(Capsule::connection()->transactionLevel())->toBe(1);

            return 'ok';
        });

        expect($result)->toBe('ok');
        expect(Capsule::connection()->transactionLevel())->toBe(0);
        expect(getTransactionItemValue())->toBe('new');

        try {
            DB::transaction(function () {
                TransactionItem::where(['id' => 1])->update(['value' => 'rolled-back']);

                throw new \RuntimeException('fail');
            });
        } catch (\RuntimeException $e) {
            expect($e->getMessage())->toBe('fail');
        }

        expect(Capsule::connection()->transactionLevel())->toBe(0);
        expect(getTransactionItemValue())->toBe('new');
    } finally {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($origApp);
    }
});

test('model getConnection transaction covers model writes', function () {
    expect((new TransactionItem)->getConnection())->toBe(Capsule::connection());

    $write = function () {
        TransactionItem::where(['id' => 1])->update(['value' => 'new']);

        expect(Capsule::connection()->transactionLevel())->toBe(1);

        return 'ok';
    };

    $result = (new TransactionItem)->getConnection()->transaction($write);

    expect($result)->toBe('ok');
    expect(Capsule::connection()->transactionLevel())->toBe(0);
    expect(getTransactionItemValue())->toBe('new');

    $write = function () {
        TransactionItem::where(['id' => 1])->update(['value' => 'rolled-back']);

        throw new \RuntimeException('fail');
    };

    try {
        (new TransactionItem)->getConnection()->transaction($write);
    } catch (\RuntimeException $e) {
        expect($e->getMessage())->toBe('fail');
    }

    expect(Capsule::connection()->transactionLevel())->toBe(0);
    expect(getTransactionItemValue())->toBe('new');
});