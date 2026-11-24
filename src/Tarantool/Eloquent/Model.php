<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Eloquent;

use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\SoftDeletes;
use Tarantool\Nosql\Query\Builder;
use Tarantool\Nosql\ReadOnlyRecord;

abstract class Model extends BaseModel
{
    /**
     * Normalize string 'null' representations from Tarantool tuples.
     * 
     * @param string $key
     * @return mixed|null
     */

    /**
     * Intercept static calls (e.g., User::find(1), User::create([...]))
     */
    public static function __callStatic($method, $parameters)
    {
        // FIXED: in-memory methods must NOT go to Builder.
        // Same safe list as __call, but for static context.
        // Without this, static::hydrate() is forwarded to Builder::hydrate() which does not exist.
        $safeInMemoryMethods = [
            'hydrate',
            'newCollection',
            'newFromBuilder',
            'qualifyColumn',
            'qualifyColumns',
            'getMorphClass',
            'getKey',
        ];

        if (in_array($method, $safeInMemoryMethods, true)) {
            $instance = new static();
            return $instance->$method(...$parameters);
        }

        static::validateTarantoolConfig();

        $instance = new static();

        // 1. Dynamically resolve connection name from model property, 
        //    runtime override, or fallback to 'tarantool'
        $connectionName = property_exists($instance, 'connection') && $instance->connection 
            ? $instance->connection 
            : (static::$connection ?? 'tarantool');

        // 2. Get the connection configuration safely
        $config = config("database.connections.{$connectionName}", []);
        $dbPrefix = $config['database'] ?? null;

        // 3. Resolve the table/space name idempotently
        $table = $instance->getTable();
        $spaceName = $table;

        if ($dbPrefix) {
            $prefixString = "{$dbPrefix}_";
            $unprefixedTable = str_starts_with($table, $prefixString) ? substr($table, strlen($prefixString)) : $table;
            $spaceName = "{$prefixString}{$unprefixedTable}";
        }
        
        $builder = new Builder(
            app("tarantool.connection.{$connectionName}"),
            $spaceName,
            $instance->getKeyName(),
            $instance->schema ?? []
        );

        // Casts drive conversion in Builder. No format guessing.
        $builder->withCasts($instance->getCasts());

        return $builder->$method(...$parameters);
    }

    /**
     * Override BaseModel::on() so it returns our Query Builder,
     * not Laravel's Eloquent Builder. Otherwise on()->call() fails.
     */
    public static function on($connection = null)
    {
        static::validateTarantoolConfig();

        $instance = new static();

        $connection = $connection
            ?? (property_exists($instance, 'connection') && $instance->connection ? $instance->connection : (static::$connection ?? 'tarantool'));

        $config = config("database.connections.{$connection}", []);
        if (empty($config)) {
            $fallback = $instance->connection ?? (static::$connection ?? 'tarantool');
            $config = config("database.connections.{$fallback}", []);
        }
        $dbPrefix = $config['database'] ?? null;

        $table = $instance->getTable();
        $spaceName = $table;
        if ($dbPrefix) {
            $prefixString = "{$dbPrefix}_";
            $unprefixedTable = str_starts_with($table, $prefixString) ? substr($table, strlen($prefixString)) : $table;
            $spaceName = "{$prefixString}{$unprefixedTable}";
        }

        // Don't trust $connection for the binding - it may be 'default' in Pest
        // Try requested, then tarantool (the one __callStatic uses), then default
        $tarantoolConnection = null;
        foreach (["tarantool.connection.{$connection}", "tarantool.connection.tarantool", "tarantool.connection.default"] as $binding) {
            try {
                $candidate = app($binding);
                if ($candidate instanceof \Tarantool\Nosql\Connection) {
                    $tarantoolConnection = $candidate;
                    break;
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        if ($tarantoolConnection === null) {
            // Let it throw with the original name if nothing worked
            $tarantoolConnection = app("tarantool.connection.{$connection}");
        }

        $builder = new Builder(
            $tarantoolConnection,
            $spaceName,
            $instance->getKeyName(),
            $instance->schema ?? []
        );

        $builder->withCasts($instance->getCasts());

        return $builder;
    }

    /**
     * Intercept instance method calls to block misuse.
     */
    public function __call($method, $parameters)
    {
        $safeInMemoryMethods = [
            'hydrate',
            'newCollection',
            'newFromBuilder',
            'qualifyColumn',
            'qualifyColumns',
            'getMorphClass',
            'getKey',
        ];

        if (in_array($method, $safeInMemoryMethods, true)) {
            return parent::__call($method, $parameters);
        }

        throw new \BadMethodCallException(
            "Method [" . static::class . "::{$method}] cannot be called dynamically or on an instance. Use static context [ClassName::{$method}()] instead."
        );
    }

    /**
     * Execute a raw expression or Lua script against the Tarantool connection.
     */
    public static function raw(string $expression)
    {
        return app('tarantool.connection.tarantool')->evaluate($expression);
    }
    
    /**
     * Enforce Model Instance Immutability: Block $user->save()
     */
    public function save(array $options = [])
    {
        throw new \BadMethodCallException(
            "Model instances are immutable. Direct execution of \$user->save() is disabled. Use static context instead: " . static::class . "::update([...])"
        );
    }

    /**
     * Enforce Model Instance Immutability: Block $user->update()
     */
    public function update(array $attributes = [], array $options = [])
    {
        throw new \BadMethodCallException(
            "Model instances are immutable. Direct execution of \$user->update() is disabled. Use static context instead: " . static::class . "::update([...])"
        );
    }

    /**
     * Enforce Model Instance Immutability: Block $user->delete()
     */
    public function delete()
    {
        throw new \BadMethodCallException(
            "Model instances are immutable. Direct execution of \$user->delete() is disabled. Use static context instead: " . static::class . "::delete(\$id)"
        );
    }

    /**
     * Enforce all zero-introspection and schema rules statically.
     */
    protected static function validateTarantoolConfig(): void
    {
        $instance = new static();

        if (empty($instance->schema)) {
            throw new \RuntimeException(
                "Model [" . static::class . "] must explicitly define a non-empty \$schema array to enforce zero-introspection mapping."
            );
        }

        $usesSoftDeletes = in_array(SoftDeletes::class, class_uses_recursive($instance), true);

        if ($usesSoftDeletes) {
            $deletedAtColumn = method_exists($instance, 'getDeletedAtColumn') 
                ? $instance->getDeletedAtColumn() 
                : 'deleted_at';

            if (!in_array($deletedAtColumn, $instance->schema, true)) {
                throw new \RuntimeException(
                    "Model [" . static::class . "] uses SoftDeletes, but the column '{$deletedAtColumn}' is missing from the explicit \$schema array."
                );
            }
        }

        $primaryKey = $instance->getKeyName();
        if (!in_array($primaryKey, $instance->schema, true)) {
            throw new \RuntimeException(
                "Model [" . static::class . "] primary key '{$primaryKey}' is missing from the explicit \$schema array."
            );
        }
    }

    public function getAttributeValue($key)
    {
        $raw = $this->attributes[$key] ?? null;

        // Datetime cast prioritized, same as Builder. Int must error, never timestamp.
        // Parent would silently do setTimestamp on int, so guard here.
        // No space format read, value only. Without cast, let parent return as is.
        $casts = $this->getCasts();
        $castType = null;
        if (isset($casts[$key])) {
            $c = trim((string) $casts[$key]);
            $pos = strpos($c, ':');
            if ($pos !== false) {
                $c = substr($c, 0, $pos);
            }
            $castType = strtolower($c);
        }
        $isDateCast = in_array($castType, ['datetime', 'immutable_datetime', 'timestamp', 'custom_datetime', 'date', 'immutable_date', 'custom_date'], true);
        if ($isDateCast && (is_int($raw) || is_float($raw))) {
            throw new \InvalidArgumentException(
                "Field '{$key}' with datetime cast expects string or DateTime, got int/float. Int timestamps are not allowed."
            );
        }
        if ($isDateCast && is_string($raw) && $raw !== '' && ctype_digit(trim($raw))) {
            throw new \InvalidArgumentException(
                "Field '{$key}' with datetime cast expects string 'Y-m-d H:i:s' or DateTime, got numeric string '{$raw}'. Int timestamps are not allowed."
            );
        }

        // If attributes hold a Decimal object, turn it into string before
        // Laravel's decimal cast sees it. No import of 3rd party Decimal,
        // check by class name.
        if (is_object($raw)) {
            $class = strtolower(get_class($raw));
            if (str_contains($class, 'decimal') && (method_exists($raw, '__toString') || method_exists($raw, 'toString'))) {
                $this->attributes[$key] = method_exists($raw, '__toString') ? (string) $raw : (string) $raw->toString();
            }
        }

        $value = parent::getAttributeValue($key);

        if (is_string($value) && strtolower($value) === 'null') {
            return null;
        }

        // Even if parent returned a Decimal object, Model must return string for decimal casts.
        if (is_object($value)) {
            $class = strtolower(get_class($value));
            if (str_contains($class, 'decimal') && (method_exists($value, '__toString') || method_exists($value, 'toString'))) {
                return method_exists($value, '__toString') ? (string) $value : (string) $value->toString();
            }
        }

        return $value;
    }
}