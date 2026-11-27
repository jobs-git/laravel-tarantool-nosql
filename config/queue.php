<?php

return [
    'connections' => [
        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'), // null = default connection
            'table' => 'jobs',
            'model' => env('DB_QUEUE_MODEL'),
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ],
    ],

    'failed' => [
        'driver' => env('QUEUE_FAILED_DRIVER', 'database-uuids'),
        'database' => env('DB_FAILED_CONNECTION'), // null = default connection
        'table' => 'failed_jobs',
    ],
];