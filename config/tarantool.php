<?php

return [
    'driver' => 'tarantool',
    'database' => env('TARANTOOL_DATABASE', env('DB_DATABASE', 'app')),
    'host' => env('TARANTOOL_HOST', env('DB_HOST', '127.0.0.1')),
    'port' => (int) env('TARANTOOL_PORT', env('DB_PORT', 3301)),
    'username' => env('TARANTOOL_USERNAME', env('DB_USERNAME', 'tarantool')),
    'password' => env('TARANTOOL_PASSWORD', env('DB_PASSWORD', '')),
    'prefix' => env('TARANTOOL_PREFIX', env('DB_PREFIX', '')),
    'connection_level' => env('DB_CONNECTION_LEVEL', 'basic'),
];