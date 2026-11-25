<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Traits;

use Illuminate\Database\Eloquent\SoftDeletes;
use Tarantool\Nosql\Query\Builder;

trait HasTarantool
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
        static::validateTarantoolConfig();

        $instance = new static();

        $connectionName = 'tarantool';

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
            $instance->schema ?? [],
            static::class
        );

        return $builder->$method(...$parameters);
    }

    public function setTarantoolFromBuilder(bool $value = true): void
    {
        $this->tarantoolFromBuilder = $value;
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
        return app('tarantool.connection.tarantool')->evaluate($expression);
    }

    /**
     * Call a stored procedure (Lua function) on the Tarantool server.
     */
    public static function call(string $procedure, ...$arguments)
    {
        $connectionName = static::$connection ?? 'tarantool';
        $connection = app("tarantool.connection.{$connectionName}");

        $client = $connection->getTarantoolClient();

        if (count($arguments) === 1 && is_array($arguments[0])) {
            $response = $client->call($procedure, $arguments[0]);
        } else {
            $response = $client->call($procedure, ...$arguments);
        }

        return (array) $response;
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

        $value = parent::getAttributeValue($key);

        if (is_string($value) && strtolower($value) === 'null') {
            return null;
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
                    return collect($value);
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