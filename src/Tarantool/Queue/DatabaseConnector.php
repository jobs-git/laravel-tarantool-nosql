<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Queue;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Queue\Connectors\ConnectorInterface;
use Illuminate\Queue\DatabaseQueue as LaravelDatabaseQueue;
use Tarantool\Nosql\Connection;

class DatabaseConnector implements ConnectorInterface
{
    public function __construct(protected ConnectionResolverInterface $db)
    {
    }

    public function connect(array $config): object
    {
        $connectionName = $config['connection'] ?? null;
        $connection = $this->db->connection($connectionName);

        if ($connection instanceof Connection) {
            return new DatabaseQueue(
                $connection,
                $config['table'] ?? 'jobs',
                $config['queue'] ?? 'default',
                $config['retry_after'] ?? 90,
                $config['after_commit'] ?? false,
                $config['model'] ?? null
            );
        }

        return new LaravelDatabaseQueue(
            $connection,
            $config['table'] ?? 'jobs',
            $config['queue'] ?? 'default',
            $config['retry_after'] ?? 90,
            $config['after_commit'] ?? false
        );
    }
}