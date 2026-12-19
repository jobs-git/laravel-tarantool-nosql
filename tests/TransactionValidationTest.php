<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Tarantool\Nosql\Connection;
use Tarantool\Nosql\Eloquent\Model;

// Why three cases:
// 1. DB and app() return different connections. Proves the Model uses
//    DB::connection(), not app('tarantool.connection.tarantool').
// 2. app() binding is missing, like in production. Proves it does not
//    throw BindingResolutionException when that binding does not exist.
// 3. Transaction state is on DB::connection(), not app(), so
//    DB::connection('tarantool')->transaction(...) is the one
//    covering Model writes.

class ServiceType extends Model
{
    protected $table = 'service_types';
    protected $primaryKey = 'id';
    public $schema = ['id', 'name'];
    protected $casts = ['id' => 'integer', 'name' => 'string'];
}

function makeConnection(): Connection
{
    return new Connection([
        'driver' => 'tarantool',
        'host' => '127.0.0.1',
        'port' => 3301,
        'database' => 'app',
        'user' => 'guest',
        'password' => '',
    ], 'tarantool');
}

function getBuilderConnection($builder)
{
    if (is_object($builder) && method_exists($builder, 'getConnection')) {
        try {
            $conn = $builder->getConnection();
            if ($conn !== null) {
                return $conn;
            }
        } catch (Throwable $e) {
        }
    }

    if (is_object($builder)) {
        $ref = new ReflectionObject($builder);
        if ($ref->hasProperty('connection')) {
            $prop = $ref->getProperty('connection');
            $prop->setAccessible(true);
            return $prop->getValue($builder);
        }
        if (method_exists($builder, 'getQuery')) {
            return getBuilderConnection($builder->getQuery());
        }
    }

    return null;
}

beforeEach(function () {
    $this->origTestConnection = $GLOBALS['__test_tarantool_connection'] ?? null;
    $this->origTestApp = $GLOBALS['__test_app'] ?? null;
});

afterEach(function () {
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication(null);

    if (isset($this->origTestConnection)) {
        $GLOBALS['__test_tarantool_connection'] = $this->origTestConnection;
    } else {
        unset($GLOBALS['__test_tarantool_connection']);
    }
    if (isset($this->origTestApp)) {
        $GLOBALS['__test_app'] = $this->origTestApp;
    }
});

it('uses DB::connection, not app(), for Model::where', function () {
    $dbConnection = makeConnection();
    $appConnection = makeConnection();

    $GLOBALS['__test_tarantool_connection'] = $appConnection;

    $capsule = new Capsule;
    $capsule->getDatabaseManager()->extend('tarantool', fn () => $dbConnection);
    $capsule->addConnection(['driver' => 'tarantool', 'database' => 'app'], 'tarantool');

    $container = new Container;
    $container->instance('db', $capsule->getDatabaseManager());
    Facade::setFacadeApplication($container);

    $builder = ServiceType::where(['id' => 1]);

    $resolved = getBuilderConnection($builder);

    expect($resolved)->not->toBeNull();
    expect($resolved)->toBe($dbConnection);
    expect($resolved)->not->toBe($appConnection);
});

it('does not throw when app binding is missing', function () {
    $dbConnection = makeConnection();

    unset($GLOBALS['__test_tarantool_connection']);
    unset($GLOBALS['__test_app']);

    $capsule = new Capsule;
    $capsule->getDatabaseManager()->extend('tarantool', fn () => $dbConnection);
    $capsule->addConnection(['driver' => 'tarantool', 'database' => 'app'], 'tarantool');

    $container = new Container;
    $container->instance('db', $capsule->getDatabaseManager());
    Facade::setFacadeApplication($container);

    $builder = ServiceType::where(['id' => 1]);

    $resolved = getBuilderConnection($builder);

    expect($resolved)->not->toBeNull();
    expect($resolved)->toBe($dbConnection);
});

it('keeps transaction state on DB::connection, not app()', function () {
    $dbConnection = makeConnection();
    $appConnection = makeConnection();

    $GLOBALS['__test_tarantool_connection'] = $appConnection;

    $capsule = new Capsule;
    $capsule->getDatabaseManager()->extend('tarantool', fn () => $dbConnection);
    $capsule->addConnection(['driver' => 'tarantool', 'database' => 'app'], 'tarantool');

    $container = new Container;
    $container->instance('db', $capsule->getDatabaseManager());
    Facade::setFacadeApplication($container);

    $builder = ServiceType::where(['id' => 1]);

    $resolved = getBuilderConnection($builder);

    expect($resolved)->toBe($dbConnection);
    expect($resolved)->toBe(DB::connection('tarantool'));
    expect($resolved)->not->toBe($appConnection);
    expect(DB::connection('tarantool')->transactionLevel())->toBe(0);

    $called = false;
    DB::connection('tarantool')->afterCommit(function () use (&$called) {
        $called = true;
    });
    expect($called)->toBeTrue();
});