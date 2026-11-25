<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Eloquent;

use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Tarantool\Nosql\Connection;
use Tarantool\Nosql\Query\Builder;
use Tarantool\Nosql\ReadOnlyRecord;
use Throwable;

abstract class Model extends BaseModel
{
    protected bool $tarantoolFromBuilder = false;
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
        
        $connection = static::resolveTarantoolConnection($connectionName);

        $builder = new Builder(
            $connection,
            $spaceName,
            $instance->getKeyName(),
            $instance->schema ?? [],
            static::class
        );

        // Casts drive conversion in Builder. No format guessing.
        $builder->withCasts($instance->getCasts());

        return $builder->$method(...$parameters);
    }

    public function setTarantoolFromBuilder(bool $value = true): void
    {
        $this->tarantoolFromBuilder = $value;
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
        // Try requested, then tarantool, then default
        $tarantoolConnection = null;
        $last = null;
        foreach (array_values(array_unique([$connection, 'tarantool', 'default'])) as $candidateName) {
            try {
                $tarantoolConnection = static::resolveTarantoolConnection($candidateName);
                break;
            } catch (Throwable $e) {
                $last = $e;
                continue;
            }
        }

        if ($tarantoolConnection === null) {
            throw new \RuntimeException(
                "Unable to resolve Tarantool connection. Tried: {$connection}, tarantool, default",
                0,
                $last
            );
        }

        $builder = new Builder(
            $tarantoolConnection,
            $spaceName,
            $instance->getKeyName(),
            $instance->schema ?? [],
            static::class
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
     * Enforce Model Instance Immutability: Block $user->name = 'x'
     */
    public function __set($key, $value)
    {
        throw new \RuntimeException(
            "Tarantool strict standard enforced: Returned records are read-only. " .
            "Cannot mutate '{$key}' directly; use " . static::class . "::where(['id' => \$id])->update([...])."
        );
    }

    /**
     * Enforce Model Instance Immutability: Block unset($user->name)
     */
    public function __unset($key)
    {
        throw new \RuntimeException(
            "Tarantool strict standard enforced: Returned records are read-only. Cannot unset '{$key}'."
        );
    }

    /**
     * Enforce Model Instance Immutability: Block $user['name'] = 'x'
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        throw new \RuntimeException(
            "Tarantool strict standard enforced: Returned records are read-only. " .
            "Cannot mutate '{$offset}' directly; use " . static::class . "::where(['id' => \$id])->update([...])."
        );
    }

    /**
     * Enforce Model Instance Immutability: Block unset($user['name'])
     */
    public function offsetUnset(mixed $offset): void
    {
        throw new \RuntimeException(
            "Tarantool strict standard enforced: Returned records are read-only. Cannot unset '{$offset}'."
        );
    }

    /**
     * Enforce Model Instance Immutability: Block $user->push()
     */
    public function push()
    {
        throw new \BadMethodCallException(
            "Model instances are immutable. Direct execution of \$user->push() is disabled."
        );
    }

    /**
     * Enforce Model Instance Immutability: Block $user->touch()
     */
    public function touch($attribute = null)
    {
        throw new \BadMethodCallException(
            "Model instances are immutable. Direct execution of \$user->touch() is disabled."
        );
    }

    /**
     * Enforce Model Instance Immutability: Block $user->increment()
     */
    public function increment($column, $amount = 1, array $extra = [])
    {
        throw new \BadMethodCallException(
            "Model instances are immutable. Direct execution of \$user->increment() is disabled. Use static context instead: " . static::class . "::where(['id' => \$id])->update([...])"
        );
    }

    /**
     * Enforce Model Instance Immutability: Block $user->decrement()
     */
    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw new \BadMethodCallException(
            "Model instances are immutable. Direct execution of \$user->decrement() is disabled. Use static context instead: " . static::class . "::where(['id' => \$id])->update([...])"
        );
    }

    /**
     * Execute a raw expression or Lua script against the Tarantool connection.
     */
    public static function raw(string $expression)
    {
        return static::resolveTarantoolConnection('tarantool')->evaluate($expression);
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

    /**
     * Primary path is DB::connection(), which is what the ServiceProvider
     * registers via DB::extend('tarantool', ...).
     *
     * The app('tarantool.connection.*') path is kept only as a fallback
     * for Capsule-only / test setups where the DB manager is not bootstrapped
     * but app() was stubbed to return a Capsule connection.
     *
     * Only our own "is not a Tarantool connection" error is fatal.
     * Any other error from DB::connection(), including "A facade root
     * has not been set" in tests, falls through to the app() fallback.
     */
    protected static function resolveTarantoolConnection(string $connectionName): Connection
    {
        $dbError = null;

        try {
            $conn = DB::connection($connectionName);

            if ($conn instanceof Connection) {
                return $conn;
            }

            throw new \RuntimeException(
                "Connection [{$connectionName}] is not a Tarantool connection, got " .
                (is_object($conn) ? get_class($conn) : gettype($conn)) . "."
            );
        } catch (Throwable $e) {
            if ($e instanceof \RuntimeException
                && str_starts_with($e->getMessage(), "Connection [{$connectionName}] is not a Tarantool")
            ) {
                throw $e;
            }

            $dbError = $e;
        }

        try {
            $conn = app("tarantool.connection.{$connectionName}");

            if ($conn instanceof Connection) {
                return $conn;
            }

            throw new \RuntimeException("Connection [{$connectionName}] is not a Tarantool connection.");
        } catch (Throwable $e) {
            if ($e instanceof \RuntimeException
                && str_starts_with($e->getMessage(), "Connection [{$connectionName}] is not a Tarantool")
            ) {
                throw $e;
            }

            throw new \RuntimeException(
                "Unable to resolve Tarantool connection [{$connectionName}]. " .
                "Register it via DB::extend('tarantool', ...) and use DB::connection('{$connectionName}').",
                0,
                $dbError ?? $e
            );
        }
    }

    public function getAttributeValue($key)
    {
        $raw = $this->attributes[$key] ?? null;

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

        if ($this->tarantoolFromBuilder && $isDateCast) {
            if ($raw === null) {
                return null;
            }
            if (is_string($raw) && strtolower(trim($raw)) === 'null') {
                return null;
            }
            if ($raw instanceof \DateTimeInterface) {
                $dt = $raw instanceof \DateTimeImmutable ? $raw : new \DateTimeImmutable($raw->format('Y-m-d H:i:s.u'), $raw->getTimezone() ?: null);
                if (in_array($castType, ['date', 'immutable_date', 'custom_date'], true)) {
                    $dt = $dt->setTime(0, 0, 0, 0);
                }
                return $dt;
            }
            if (is_string($raw) && $raw !== '') {
                $dt = new \DateTimeImmutable($raw);
                if (in_array($castType, ['date', 'immutable_date', 'custom_date'], true)) {
                    $dt = $dt->setTime(0, 0, 0, 0);
                }
                return $dt;
            }
        }

        if ($this->tarantoolFromBuilder && $castType === null && $raw instanceof \DateTimeInterface) {
            return $raw instanceof \DateTimeImmutable ? $raw : new \DateTimeImmutable($raw->format('Y-m-d H:i:s.u'), $raw->getTimezone() ?: null);
        }

        if (in_array($castType, ['array', 'json', 'object', 'collection'], true)) {
            if ($raw === null) {
                return null;
            }
            if (is_array($raw)) {
                if ($castType === 'object') {
                    return json_decode((string) json_encode($raw));
                }
                if ($castType === 'collection') {
                    return collect($raw);
                }
                return $raw;
            }
            if (is_object($raw)) {
                if ($castType === 'object') {
                    return json_decode((string) json_encode($raw));
                }
                $decoded = json_decode((string) json_encode($raw), true);
                if ($castType === 'collection') {
                    return collect(is_array($decoded) ? $decoded : []);
                }
                return is_array($decoded) ? $decoded : $raw;
            }
        }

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

        if (is_object($value)) {
            $class = strtolower(get_class($value));
            if (str_contains($class, 'decimal') && (method_exists($value, '__toString') || method_exists($value, 'toString'))) {
                return method_exists($value, '__toString') ? (string) $value : (string) $value->toString();
            }
        }

        return $value;
    }

        public function castAttribute($key, $value)
    {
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

        if (in_array($castType, ['array', 'json', 'object', 'collection'], true)) {
            if ($value === null) {
                return null;
            }
            if (is_string($value) && strtolower(trim($value)) === 'null') {
                return null;
            }
            if (is_array($value)) {
                if ($castType === 'object') {
                    return json_decode((string) json_encode($value));
                }
                if ($castType === 'collection') {
                    return collect(is_array($value) ? $value : []);
                }
                return $value;
            }
            if (is_object($value)) {
                if ($castType === 'object') {
                    return json_decode((string) json_encode($value));
                }
                $decoded = json_decode((string) json_encode($value), true);
                if ($castType === 'collection') {
                    return collect(is_array($decoded) ? $decoded : []);
                }
                return is_array($decoded) ? $decoded : $value;
            }
        }

        return parent::castAttribute($key, $value);
    }

    public function fromJson($value, $asObject = false)
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_object($value)) {
            $decoded = json_decode((string) json_encode($value), true);
            return is_array($decoded) ? $decoded : $value;
        }
        return parent::fromJson($value);
    }
}