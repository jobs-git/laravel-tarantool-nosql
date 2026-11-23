<?php

namespace Tarantool\Nosql\Schema;

use Closure;
use Illuminate\Database\DatabaseManager;

class Schema
{
    public static function connection($name = null)
    {
        $connection = static::resolveConnection($name ?? 'tarantool');

        return $connection->getSchemaBuilder();
    }

    protected static function resolveConnection($name)
    {
        try {
            $c = app("tarantool.connection.{$name}");

            if ($c instanceof \Tarantool\Nosql\Connection) {
                return $c;
            }
        } catch (\Error $e) {
            throw $e;
        } catch (\Throwable $e) {
        }

        try {
            $db = app('db');

            if ($db instanceof DatabaseManager) {
                $conn = $db->connection($name);

                if ($conn instanceof \Tarantool\Nosql\Connection) {
                    return $conn;
                }
            }
        } catch (\Error $e) {
            throw $e;
        } catch (\Throwable $e) {
        }

        try {
            $c = app('db.connection');

            if ($c instanceof \Tarantool\Nosql\Connection) {
                return $c;
            }
        } catch (\Error $e) {
            throw $e;
        } catch (\Throwable $e) {
        }

        throw new \RuntimeException(
            "Tarantool connection '{$name}' not found. Bind it as tarantool.connection.{$name} or via the DB manager."
        );
    }

    protected static function builder()
    {
        return static::connection('tarantool');
    }

    public static function create($table, Closure $callback)
    {
        return static::builder()->create($table, $callback);
    }

    public static function drop($table)
    {
        return static::builder()->drop($table);
    }

    public static function dropIfExists($table)
    {
        return static::builder()->dropIfExists($table);
    }

    public static function hasTable($table)
    {
        return static::builder()->hasTable($table);
    }

    public static function hasColumn($table, $column)
    {
        return static::builder()->hasColumn($table, $column);
    }

    public static function table($table, Closure $callback)
    {
        return static::builder()->table($table, $callback);
    }

    public static function __callStatic($method, $args)
    {
        return static::builder()->$method(...$args);
    }
}