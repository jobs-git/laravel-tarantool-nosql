<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Connection;

test('it reads DB_CONNECTION from environment', function () {
    $dbConnection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? ($_SERVER['DB_CONNECTION'] ?? null));

    expect($dbConnection)->toBe('tarantool');
    expect(config('database.default'))->toBe('tarantool');
    expect(config('database.default'))->toBe($dbConnection);
});

test('it uses tarantool as Capsule default connection when DB_CONNECTION is tarantool', function () {
    $connection = Capsule::connection();

    expect($connection)->toBeInstanceOf(Connection::class);
    expect($connection->getConfig('driver'))->toBe('tarantool');
    expect($connection->getConfig('driver'))->toBe(getenv('DB_CONNECTION'));
});

test('it resolves Capsule connection tarantool to Tarantool Connection', function () {
    $connection = Capsule::connection('tarantool');

    expect($connection)->toBeInstanceOf(Connection::class);
    expect($connection->getConfig('driver'))->toBe('tarantool');
});

test('it reads host port database from env into Capsule connection config', function () {
    $connection = Capsule::connection('tarantool');

    expect($connection->getConfig('host'))->toBe('127.0.0.1');
    expect((int) $connection->getConfig('port'))->toBe(3311);
    expect($connection->getConfig('database'))->toBe('app');
    expect($connection->getConfig('username'))->toBe('testuser');
});

test('it can run a Tarantool evaluate via Capsule connection and not MySQL', function () {
    $result = Capsule::connection()->evaluate("return 1");

    expect($result)->not->toBeNull();
});