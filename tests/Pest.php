<?php

use Illuminate\Database\Capsule\Manager as Capsule;
use Tarantool\Nosql\Connection;

$dbConnection = getenv('DB_CONNECTION') ?: ($_ENV['DB_CONNECTION'] ?? ($_SERVER['DB_CONNECTION'] ?? 'tarantool'));
$dbHost = getenv('TARANTOOL_HOST') ?: getenv('DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('TARANTOOL_PORT') ?: getenv('DB_PORT') ?: 3311);
$dbUsername = getenv('TARANTOOL_USERNAME') ?: getenv('DB_USERNAME') ?: 'testuser';
$dbPassword = getenv('TARANTOOL_PASSWORD') ?: getenv('DB_PASSWORD') ?: 'testpassword';
$dbDatabase = getenv('TARANTOOL_DATABASE') ?: getenv('DB_DATABASE') ?: 'app';

$GLOBALS['__tarantool_test_config'] = [
    'database.default' => $dbConnection,
    'database.connections.tarantool' => [
        'driver' => 'tarantool',
        'host' => $dbHost,
        'port' => $dbPort,
        'username' => $dbUsername,
        'password' => $dbPassword,
        'database' => $dbDatabase,
    ],
    'database.connections.tarantool.database' => $dbDatabase,
];

if (!function_exists('config')) {
    function config($key = null, $default = null) {
        $config = $GLOBALS['__tarantool_test_config'] ?? [
            'database.default' => 'tarantool',
            'database.connections.tarantool' => [
                'driver' => 'tarantool',
                'host' => '127.0.0.1',
                'port' => 3311,
                'username' => 'testuser',
                'password' => 'testpassword',
                'database' => 'app',
            ],
            'database.connections.tarantool.database' => 'app',
        ];

        if ($key === null) {
            return $config;
        }

        return $config[$key] ?? $default;
    }
}

if (!function_exists('app')) {
    function app($abstract = null, array $parameters = []) {
        $container = \Illuminate\Container\Container::getInstance();

        if ($abstract === null) {
            return $container;
        }

        if ($abstract === 'tarantool.connection.tarantool' || $abstract === 'db.connection') {
            return Capsule::connection();
        }

        if ($container->bound($abstract)) {
            return $container->make($abstract, $parameters);
        }

        return $container;
    }
}

$capsule = new Capsule;

$capsule->getDatabaseManager()->extend('tarantool', function ($config, $name) {
    return new Connection($config);
});

$connectionConfig = [
    'driver' => $dbConnection,
    'host' => $dbHost,
    'port' => $dbPort,
    'username' => $dbUsername,
    'password' => $dbPassword,
    'database' => $dbDatabase,
];

$capsule->addConnection($connectionConfig, 'tarantool');
$capsule->addConnection($connectionConfig, 'default');
$capsule->getDatabaseManager()->setDefaultConnection($dbConnection);
$capsule->setAsGlobal();
$capsule->bootEloquent();