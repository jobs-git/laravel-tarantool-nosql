<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Eloquent;

use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Tarantool\Nosql\Connection;
use Tarantool\Nosql\Query\Builder;
use Tarantool\Nosql\Relations\BelongsTo;
use Tarantool\Nosql\Relations\BelongsToMany;
use Tarantool\Nosql\Relations\HasMany;
use Tarantool\Nosql\Relations\HasManyThrough;
use Tarantool\Nosql\Relations\HasOne;
use Tarantool\Nosql\Relations\HasOneThrough;
use Tarantool\Nosql\Relations\MorphMany;
use Tarantool\Nosql\Relations\MorphOne;
use Tarantool\Nosql\Relations\MorphTo;
use Throwable;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Tarantool\Nosql\Support\Uuid;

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
     * Single place that builds a Tarantool Builder for relations.
     * Same prefix + connection + casts logic as __callStatic / on().
     * Relations call newQuery(), not __callStatic / on().
     * Without this, newQuery() returns SQL Builder -> prepare() on null.
     */
    public function newTarantoolBuilder(): Builder
    {
        static::validateTarantoolConfig();

        $connectionName = property_exists($this, 'connection') && $this->connection
            ? $this->connection
            : (static::$connection ?? 'tarantool');

        $config = config("database.connections.{$connectionName}", []);
        $dbPrefix = $config['database'] ?? null;

        $table = $this->getTable();
        $spaceName = $table;
        if ($dbPrefix) {
            $prefixString = "{$dbPrefix}_";
            $unprefixed = str_starts_with($table, $prefixString) ? substr($table, strlen($prefixString)) : $table;
            $spaceName = "{$prefixString}{$unprefixed}";
        }

        $connection = static::resolveTarantoolConnection($connectionName);

        $builder = new Builder(
            $connection,
            $spaceName,
            $this->getKeyName(),
            $this->schema ?? [],
            static::class
        );

        $builder->withCasts($this->getCasts());

        return $builder;
    }

    protected function asDateTime($value)
    {
        if ($value instanceof CarbonInterface) {
            return Carbon::instance($value);
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        return Carbon::parse($value);
    }

    public static function hydrate(array $items)
    {
        $instance = new static;
        $models = [];
        foreach ($items as $attributes) {
            $model = new static;
            if (is_array($attributes) && $attributes !== [] && array_is_list($attributes)) {
                $assoc = [];
                foreach (($model->schema ?? []) as $i => $col) {
                    $assoc[$col] = $attributes[$i] ?? null;
                }
                $attributes = $assoc;
            }
            $model->setRawAttributes((array) $attributes, true);
            $model->exists = true;
            // FIXED: hydrate is Laravel in-memory, not a Tarantool read.
            // Leave tarantoolFromBuilder false so getAttributeValue falls
            // through to parent -> castAttribute -> asDateTime -> Carbon.
            // Builder::get() sets it true, so where()->first() returns
            // DateTimeImmutable. Same model, same cast, two paths.
            $model->tarantoolFromBuilder = false;
            $models[] = $model;
        }
        return $instance->newCollection($models);
    }

    // FIXED: remove the _at inference. Do not infer datetime from a column
    // name. A column named created_at can be unsigned in Tarantool, and
    // inferring datetime makes Builder throw for int 100 in Range tests
    // and makes the no-cast int test throw InvalidArgumentException
    // instead of letting Tarantool throw RequestFailed.
    public function getCasts()
    {
        return parent::getCasts();
    }
    public function newQuery()
    {
        return $this->newTarantoolBuilder();
    }

    public function newModelQuery()
    {
        return $this->newTarantoolBuilder();
    }

    protected function newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation)
    {
        if ($query instanceof Builder) {
            return new BelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
        }
        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }

    protected function newHasOne($query, $parent, $foreignKey, $localKey)
    {
        if ($query instanceof Builder) {
            return new HasOne($query, $parent, $foreignKey, $localKey);
        }
        return parent::newHasOne($query, $parent, $foreignKey, $localKey);
    }

    protected function newHasMany($query, $parent, $foreignKey, $localKey)
    {
        if ($query instanceof Builder) {
            return new HasMany($query, $parent, $foreignKey, $localKey);
        }
        return parent::newHasMany($query, $parent, $foreignKey, $localKey);
    }

    protected function newBelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName = null)
    {
        if ($query instanceof Builder) {
            return new BelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);
        }
        return parent::newBelongsToMany($query, $parent, $table, $foreignPivotKey, $relatedPivotKey, $parentKey, $relatedKey, $relationName);
    }

    protected function newMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation)
    {
        if ($query instanceof Builder) {
            return new MorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
        }
        return parent::newMorphTo($query, $parent, $foreignKey, $ownerKey, $type, $relation);
    }

    protected function newMorphOne($query, $parent, $type, $id, $localKey)
    {
        if ($query instanceof Builder) {
            return new MorphOne($query, $parent, $type, $id, $localKey);
        }
        return parent::newMorphOne($query, $parent, $type, $id, $localKey);
    }

    protected function newMorphMany($query, $parent, $type, $id, $localKey)
    {
        if ($query instanceof Builder) {
            return new MorphMany($query, $parent, $type, $id, $localKey);
        }
        return parent::newMorphMany($query, $parent, $type, $id, $localKey);
    }

    protected function newHasOneThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey)
    {
        if ($query instanceof Builder) {
            return new HasOneThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey);
        }
        return parent::newHasOneThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey);
    }

    protected function newHasManyThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey)
    {
        if ($query instanceof Builder) {
            return new HasManyThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey);
        }
        return parent::newHasManyThrough($query, $parent, $throughParent, $firstKey, $secondKey, $localKey, $localThroughKey);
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
            if ($pos !== false) $c = substr($c, 0, $pos);
            $castType = strtolower($c);
        }
        $isDateCast = in_array($castType, ['datetime','immutable_datetime','timestamp','custom_datetime','date','immutable_date','custom_date'], true);

        // Only throw for int when there is an explicit datetime cast.
        // No cast means let Tarantool throw RequestFailed, which is what
        // the no-cast int test expects.
        if ($isDateCast) {
            if (is_int($raw) || is_float($raw)) {
                throw new \InvalidArgumentException("Field '{$key}' with datetime cast expects string or DateTime, got int/float. Int timestamps are not allowed.");
            }
            if (is_string($raw) && $raw !== '' && ctype_digit(trim($raw))) {
                throw new \InvalidArgumentException("Field '{$key}' with datetime cast expects string 'Y-m-d H:i:s' or DateTime, got numeric string '{$raw}'. Int timestamps are not allowed.");
            }
        }

        if ($this->tarantoolFromBuilder && $castType === 'string') {
            if ($raw === null) return null;
            if (is_string($raw) && strtolower(trim($raw)) === 'null') return null;
            if ($raw instanceof \DateTimeInterface) return $raw->format('Y-m-d H:i:s');
            return (string) $raw;
        }

        // FIXED: Tarantool path returns DateTimeImmutable, not Carbon.
        // This is what where()->first() tests expect at 196, 215, 234, 324, 345.
        if ($this->tarantoolFromBuilder && $isDateCast) {
            if ($raw === null) return null;
            if (is_string($raw) && strtolower(trim($raw)) === 'null') return null;
            if ($raw instanceof \DateTimeInterface) {
                $dt = $raw instanceof \DateTimeImmutable ? $raw : new \DateTimeImmutable($raw->format('Y-m-d H:i:s.u'), $raw->getTimezone() ?: null);
                if (in_array($castType, ['date','immutable_date','custom_date'], true)) $dt = $dt->setTime(0, 0, 0, 0);
                return $dt;
            }
            if (is_string($raw) && $raw !== '') {
                $dt = new \DateTimeImmutable($raw);
                if (in_array($castType, ['date','immutable_date','custom_date'], true)) $dt = $dt->setTime(0, 0, 0, 0);
                return $dt;
            }
        }

        if ($this->tarantoolFromBuilder && $castType === null && $raw instanceof \DateTimeInterface) {
            return $raw instanceof \DateTimeImmutable ? $raw : new \DateTimeImmutable($raw->format('Y-m-d H:i:s.u'), $raw->getTimezone() ?: null);
        }

        // Not from Tarantool, e.g. hydrate(): fall through to parent.
        // Parent goes through castAttribute -> asDateTime -> Carbon.
        return parent::getAttributeValue($key);
    }

    // FIXED: uuid is a Tarantool cast, not a Laravel class cast. Without
    // this, Laravel isClassCastable() treats 'uuid' as an unknown cast and
    // throws InvalidCastException($this->getModel(), ...), and the strict
    // __call above intercepts getModel before that exception is even built.
    // That is why every uuid-cast attribute access failed with getModel,
    // while decimal/datetime passed: those are Laravel primitive casts.
    protected function isClassCastable($key)
    {
        $casts = $this->getCasts();
        if (isset($casts[$key])) {
            $c = trim((string) $casts[$key]);
            $pos = strpos($c, ':');
            if ($pos !== false) {
                $c = substr($c, 0, $pos);
            }
            if (strtolower($c) === 'uuid') {
                return false;
            }
        }

        return parent::isClassCastable($key);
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

        // FIXED: uuid reads as string always, never as Support\Uuid object.
        // Builder already converts native uuid to string on Tarantool read,
        // this covers hydrate() and any raw Uuid object reaching the model,
        // and normalizes uppercase string input to canonical lowercase.
        if ($castType === 'uuid') {
            if ($value === null) {
                return null;
            }
            if ($value instanceof Uuid) {
                return (string) $value;
            }
            if (is_string($value)) {
                return (string) new Uuid($value);
            }

            throw new \InvalidArgumentException(
                "Field '{$key}' with uuid cast expects uuid, got " . get_debug_type($value) . '.'
            );
        }

        // FIXED: string cast wins over datetime inference. A DateTime raw
        // value with a string cast must become a string, not Carbon.
        if ($castType === 'string' && $value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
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
                $decoded = json_decode(json_encode($value), true);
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
    protected function setKeysForSelectQuery($query)
    {
        $query->where([$this->getKeyName() => $this->getKeyForSelectQuery()]);

        return $query;
    }

    protected function setKeysForSaveQuery($query)
    {
        $query->where([$this->getKeyName() => $this->getKeyForSaveQuery()]);

        return $query;
    }

    public function getFreshInstance()
    {
        if (! $this->exists) {
            return;
        }

        return $this->newQueryWithoutScopes()
            ->where([$this->getKeyName() => $this->getKey()])
            ->first();
    }
    public function refresh()
    {
        if (! $this->exists) {
            throw new \LogicException('Cannot refresh a model that does not exist.');
        }

        $fresh = $this->getFreshInstance();

        if ($fresh === null) {
            throw new \LogicException('Cannot refresh a model that no longer exists.');
        }

        $this->setRawAttributes($fresh->getAttributes());

        // Do not use the base load() path. It calls eagerLoadRelations()
        // on the query builder. Use the Tarantool load() below instead.
        $this->load(collect($this->relations)->except('pivot')->keys()->toArray());

        $this->syncOriginal();
        $this->syncChanges();

        return $this;
    }

    public function load($relations)
    {
        $items = is_string($relations) ? func_get_args() : (array) $relations;

        foreach ($items as $key => $value) {
            $name = is_string($key) ? $key : $value;

            if (! is_string($name) || $name === '') {
                continue;
            }

            $this->loadSingleRelation($name);
        }

        return $this;
    }

    public function loadMissing($relations)
    {
        $items = is_string($relations) ? func_get_args() : (array) $relations;

        foreach ($items as $key => $value) {
            $name = is_string($key) ? $key : $value;

            if (! is_string($name) || $name === '') {
                continue;
            }

            $first = explode('.', $name, 2)[0];

            if ($this->relationLoaded($first) && ! str_contains($name, '.')) {
                continue;
            }

            if ($this->relationLoaded($first) && str_contains($name, '.')) {
                $related = $this->getAttribute($first);

                $this->loadNestedMissing($related, explode('.', $name, 2)[1]);

                continue;
            }

            $this->loadSingleRelation($name);
        }

        return $this;
    }

    protected function loadSingleRelation(string $name): void
    {
        $parts = explode('.', $name, 2);
        $first = $parts[0];

        $this->unsetRelation($first);

        $related = $this->getAttribute($first);

        if (isset($parts[1]) && $related !== null) {
            $this->loadNestedMissing($related, $parts[1]);
        }
    }

    protected function loadNestedMissing(mixed $related, string $rest): void
    {
        if ($related instanceof \Illuminate\Database\Eloquent\Model) {
            $related->load($rest);

            return;
        }

        if ($related instanceof \Illuminate\Support\Collection) {
            foreach ($related as $item) {
                if ($item instanceof \Illuminate\Database\Eloquent\Model) {
                    $item->load($rest);
                }
            }
        }
    }
}