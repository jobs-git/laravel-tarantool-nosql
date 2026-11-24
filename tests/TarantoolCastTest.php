<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Schema\Schema;
use Tarantool\Nosql\Schema\Blueprint;
use Tarantool\Nosql\Eloquent\Model;
use Tarantool\Nosql\Support\Decimal;
use Carbon\Carbon;

class CastTestModel extends Model
{
    protected $table = 'test_casts';
    protected $schema = ['id', 'amount', 'created_at', 'birth_date', 'is_active', 'name', 'score', 'count', 'tags'];
    protected $casts = [
        'amount' => 'decimal:2',
        'created_at' => 'datetime',
        'birth_date' => 'date',
        'is_active' => 'boolean',
        'name' => 'string',
        'score' => 'float',
        'count' => 'integer',
        'tags' => 'array',
    ];
    public $timestamps = false;
    protected $guarded = [];
}

class NoCastTestModel extends Model
{
    protected $table = 'test_casts';
    protected $schema = ['id', 'amount', 'created_at', 'birth_date', 'is_active', 'name', 'score', 'count', 'tags'];
    protected $casts = [];
    public $timestamps = false;
    protected $guarded = [];
}

beforeEach(function () {
    Schema::dropIfExists('test_casts');
    Schema::create('test_casts', function (Blueprint $table) {
        $table->id('id');
        $table->decimal('amount')->nullable();
        $table->dateTime('created_at')->nullable();
        $table->date('birth_date')->nullable();
        $table->boolean('is_active')->nullable();
        $table->string('name')->nullable();
        $table->float('score')->nullable();
        $table->unsigned('count')->nullable();
        $table->array('tags')->nullable();
        $table->index('created_at');
    });
});

afterEach(function () {
    Schema::dropIfExists('test_casts');
});

test('decimal int writes and reads as string', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => 100,
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [1, 2],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->amount)->toBeString();
    expect($row->amount)->toBe('100.00');
});

test('decimal float writes and reads as string, never double', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => 12.34,
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->amount)->toBeString();
    expect($row->amount)->toBe('12.34');
    expect(is_float($row->amount))->toBeFalse();
});

test('decimal string writes and reads as string', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '99.99',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->amount)->toBe('99.99');
});

test('decimal Support Decimal object writes and reads as string', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => new Decimal('45.67'),
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->amount)->toBeString();
    expect($row->amount)->toBe('45.67');
});

test('decimal scale 2 pads to 2 places', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '12.3',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->amount)->toBe('12.30');
});

test('decimal without cast Decimal object still reads as string', function () {
    NoCastTestModel::create([
        'id' => 1,
        'amount' => new Decimal('77.77'),
        'created_at' => Carbon::parse('2024-01-01 10:00:00'),
        'birth_date' => Carbon::parse('2024-01-01'),
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = NoCastTestModel::where(['id' => 1])->first();

    expect($row->amount)->toBeString();
    expect($row->amount)->toBe('77.77');
});

test('decimal Model hydrate returns string, never object', function () {
    $model = CastTestModel::hydrate([
        ['id' => 1, 'amount' => new Decimal('10.00'), 'created_at' => '2024-01-01 10:00:00', 'birth_date' => '2024-01-01', 'is_active' => true, 'name' => 'James', 'score' => 1.5, 'count' => 1, 'tags' => []],
    ])->first();

    expect($model->amount)->toBeString();
    expect($model->amount)->toBe('10.00');
});

test('datetime Carbon writes and reads as DateTimeImmutable with cast', function () {
    $now = Carbon::parse('2024-01-01 10:00:00');

    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => $now,
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->created_at)->toBeInstanceOf(DateTimeImmutable::class);
    expect($row->created_at->format('Y-m-d H:i:s'))->toBe('2024-01-01 10:00:00');
});

test('datetime string writes and reads as DateTimeImmutable with cast', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-02-02 12:30:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->created_at)->toBeInstanceOf(DateTimeImmutable::class);
    expect($row->created_at->format('Y-m-d H:i:s'))->toBe('2024-02-02 12:30:00');
});

test('datetime DateTimeImmutable writes and reads as DateTimeImmutable with cast', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => new DateTimeImmutable('2024-03-03 09:00:00'),
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->created_at)->toBeInstanceOf(DateTimeImmutable::class);
});

test('datetime int throws with cast, never timestamp', function () {
    expect(function () {
        CastTestModel::create([
            'id' => 1,
            'amount' => '10.00',
            'created_at' => 1710000000,
            'birth_date' => '2024-01-01',
            'is_active' => true,
            'name' => 'James',
            'score' => 1.5,
            'count' => 1,
            'tags' => [],
        ]);
    })->toThrow(InvalidArgumentException::class);
});

test('datetime float throws with cast', function () {
    expect(function () {
        CastTestModel::create([
            'id' => 1,
            'amount' => '10.00',
            'created_at' => 1710000000.0,
            'birth_date' => '2024-01-01',
            'is_active' => true,
            'name' => 'James',
            'score' => 1.5,
            'count' => 1,
            'tags' => [],
        ]);
    })->toThrow(InvalidArgumentException::class);
});

test('datetime numeric string throws with cast', function () {
    expect(function () {
        CastTestModel::create([
            'id' => 1,
            'amount' => '10.00',
            'created_at' => '1710000000',
            'birth_date' => '2024-01-01',
            'is_active' => true,
            'name' => 'James',
            'score' => 1.5,
            'count' => 1,
            'tags' => [],
        ]);
    })->toThrow(InvalidArgumentException::class);
});

test('datetime where int throws with cast', function () {
    expect(function () {
        CastTestModel::where(['created_at' => ['>=' => 1710000000]])->get();
    })->toThrow(InvalidArgumentException::class);
});

test('datetime where string works with cast', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $rows = CastTestModel::where(['created_at' => ['>=' => '2024-01-01 00:00:00']])->get();

    expect(count($rows))->toBe(1);
});

test('date cast truncates to midnight', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-05-05 15:30:00',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->birth_date)->toBeInstanceOf(DateTimeImmutable::class);
    expect($row->birth_date->format('Y-m-d H:i:s'))->toBe('2024-05-05 00:00:00');
});

test('datetime Carbon works without cast, same as with cast', function () {
    $now = Carbon::parse('2024-01-01 10:00:00');

    NoCastTestModel::create([
        'id' => 1,
        'amount' => new Decimal('10.00'),
        'created_at' => $now,
        'birth_date' => Carbon::parse('2024-01-01'),
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = NoCastTestModel::where(['id' => 1])->first();

    expect($row->created_at)->toBeInstanceOf(DateTimeImmutable::class);
    expect($row->created_at->format('Y-m-d H:i:s'))->toBe('2024-01-01 10:00:00');
});

test('datetime without cast string stays string, Tarantool errors if column is datetime', function () {
    expect(function () {
        NoCastTestModel::create([
            'id' => 1,
            'amount' => new Decimal('10.00'),
            'created_at' => '2024-01-01 10:00:00',
            'birth_date' => '2024-01-01',
            'is_active' => true,
            'name' => 'James',
            'score' => 1.5,
            'count' => 1,
            'tags' => [],
        ]);
    })->toThrow(\Tarantool\Client\Exception\RequestFailed::class, 'expected datetime, got string');
});

test('datetime without cast int is not converted to timestamp', function () {
    expect(function () {
        NoCastTestModel::create([
            'id' => 1,
            'amount' => new Decimal('10.00'),
            'created_at' => 1710000000,
            'birth_date' => '2024-01-01',
            'is_active' => true,
            'name' => 'James',
            'score' => 1.5,
            'count' => 1,
            'tags' => [],
        ]);
    })->toThrow(\Tarantool\Client\Exception\RequestFailed::class, 'expected datetime, got unsigned');
});

test('int cast converts numeric string to int', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => '123',
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->count)->toBe(123);
    expect(is_int($row->count))->toBeTrue();
});

test('float cast converts int and string to float', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->score)->toBe(5.0);
    expect(is_float($row->score))->toBeTrue();
});

test('float cast converts Decimal to float', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => new Decimal('3.14'),
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->score)->toBe(3.14);
});

test('bool cast converts string true and zero', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => 'true',
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->is_active)->toBeTrue();
});

test('string cast converts DateTime to Y-m-d H-i-s', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => Carbon::parse('2024-01-01 10:00:00'),
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->name)->toBe('2024-01-01 10:00:00');
});

test('string cast converts bool to 1 and 0', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => true,
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->name)->toBe('1');
});

test('array cast array stays array', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => [5, 6, 7],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->tags)->toBe([5, 6, 7]);
});

test('array cast json string decodes to array', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => 'James',
        'score' => 1.5,
        'count' => 1,
        'tags' => '[1,2]',
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->tags)->toBe([1, 2]);
});

test('Model hydrate datetime int throws', function () {
    $model = CastTestModel::hydrate([
        ['id' => 1, 'amount' => '10.00', 'created_at' => 1710000000, 'birth_date' => '2024-01-01', 'is_active' => true, 'name' => 'James', 'score' => 1.5, 'count' => 1, 'tags' => []],
    ])->first();

    expect(function () use ($model) {
        $model->created_at;
    })->toThrow(InvalidArgumentException::class);
});

test('Model hydrate datetime Carbon becomes Carbon', function () {
    $model = CastTestModel::hydrate([
        ['id' => 1, 'amount' => '10.00', 'created_at' => new DateTimeImmutable('2024-01-01 10:00:00'), 'birth_date' => '2024-01-01', 'is_active' => true, 'name' => 'James', 'score' => 1.5, 'count' => 1, 'tags' => []],
    ])->first();

    expect($model->created_at)->toBeInstanceOf(Carbon::class);
    expect($model->created_at->format('Y-m-d H:i:s'))->toBe('2024-01-01 10:00:00');
});

test('Model hydrate datetime string becomes Carbon with cast', function () {
    $model = CastTestModel::hydrate([
        ['id' => 1, 'amount' => '10.00', 'created_at' => '2024-01-01 10:00:00', 'birth_date' => '2024-01-01', 'is_active' => true, 'name' => 'James', 'score' => 1.5, 'count' => 1, 'tags' => []],
    ])->first();

    expect($model->created_at)->toBeInstanceOf(Carbon::class);
});

test('cast is prioritized over inference, string cast wins over datetime', function () {
    CastTestModel::create([
        'id' => 1,
        'amount' => '10.00',
        'created_at' => '2024-01-01 10:00:00',
        'birth_date' => '2024-01-01',
        'is_active' => true,
        'name' => new DateTimeImmutable('2024-01-01 10:00:00'),
        'score' => 1.5,
        'count' => 1,
        'tags' => [],
    ]);

    $row = CastTestModel::where(['id' => 1])->first();

    expect($row->name)->toBeString();
    expect($row->name)->toBe('2024-01-01 10:00:00');
});

test('space is created with app prefix like vinyl sample', function () {
    $result = Capsule::connection()->evaluate("
        local space = box.space.app_test_casts
        return space and space.name or nil
    ");

    $name = is_array($result) ? ($result[0] ?? null) : $result;

    expect($name)->toBe('app_test_casts');
});