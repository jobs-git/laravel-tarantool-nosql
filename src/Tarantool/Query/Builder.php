<?php

namespace Tarantool\Nosql\Query;

use Tarantool\Client\Schema\Criteria;
use Tarantool\Client\Schema\Operations;
use Tarantool\Nosql\Connection;
use Tarantool\Nosql\ReadOnlyRecord;
use Tarantool\Nosql\Support\Decimal;

/**
 * Standardized Database Query Examples:
 *
 * // Read a single record
 * $user = User::where(['id' => $id])->first();
 *
 * // Update a single record by primary key
 * User::where(['id' => $id])->update(['status' => 'active']);
 *
 * // Call stored procedure - call() picks procedure like on() picks connection
 * // Read: 1 map input
 * User::call('get_user')->where(['id' => $id])->first();
 * User::call('get_all_active_users')->where([])->first();
 * // Write: 2 maps input - search map + update map
 * User::call('assign_closest')->where(['lat' => $lat, 'lng' => $lng])->update(['status' => 'assigned']);
 *
 * // Range select - returns many rows
 * User::where(['created_at' => ['>=' => $ts]])->limit(20)->offset(40)->get();
 * User::where(['score' => ['>' => 3]])->get(); // defaults to limit 1000
 *
 * // Multi-ID IN list - via getByKeys(), one select per key, returns Collection
 * User::where(['id' => [1,4,10]])->get(); // allowed
 *
 * // Ordering - STRICT: must be same column as where() for normal select
 * // Mismatched 4 (> + desc, >= + desc, < + asc, <= + asc): fetch with the filter
 * // iterator, reverse in PHP. Slicing those with limit()/offset() throws.
 * // first() is allowed with mismatched.
 *
 * // Casts - Model $casts drive conversion, no format guessing.
 * // decimal: -> Support\Decimal on write, string on read.
 * // datetime: string/DateTime -> DateTimeImmutable. Int throws, never timestamp.
 * // No cast: value passes through, Tarantool errors if type is wrong.
 */
class Builder
{
    protected Connection $connection;
    protected string $table;
    protected string $primaryKey;
    protected array $schema;
    /** @var array<string, array{value: mixed, operator: string}> */
    protected array $wheres = [];
    protected bool $whereCalled = false;
    protected ?int $limit = null;
    protected ?int $offset = null;
    protected bool $hasExplicitLimit = false;
    protected bool $hasExplicitOffset = false;
    protected bool $isFirstCall = false;
    protected ?string $procedure = null;
    protected ?string $orderBy = null;
    protected string $orderDirection = 'asc';
    protected static array $procedureSignatureCache = [];

    /** @var array<string,string> column => cast */
    protected array $casts = [];

    protected ?string $modelClass = null;

    public function __construct(
        Connection $connection,
        string $table,
        string $primaryKey,
        array $schema,
        ?string $modelClass = null
    ) {
        $this->connection = $connection;
        $this->table = $this->spaceName($table);
        $this->primaryKey = $primaryKey;
        $this->schema = $schema;
        $this->modelClass = $modelClass;
    }

    # Pass the PDO checks
    public function useWritePdo(): static
    {
        return $this;
    }

    public function useReadPdo(): static
    {
        return $this;
    }

    public function withCasts(array $casts): static
    {
        $this->casts = $casts;
        return $this;
    }

    public function withModel(string $modelClass): static
    {
        $this->modelClass = $modelClass;
        return $this;
    }

    public function getCasts(): array
    {
        return $this->casts;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    public function getTable(): string
    {
        return $this->table;
    }

    public function getPrimaryKey(): string
    {
        return $this->primaryKey;
    }

    public function getSchema(): array
    {
        return $this->schema;
    }

    public function getModelClass(): ?string
    {
        return $this->modelClass;
    }

    /**
     * Strip a table prefix from a column (receipts.transaction_id -> transaction_id).
     */
    protected function unqualifiedColumn(string $column): string
    {
        $pos = strrpos($column, '.');
        return $pos === false ? $column : substr($column, $pos + 1);
    }

    /**
     * Prefix a table to a space name, idempotently.
     */
    protected function spaceName(string $table): string
    {
        $db = '';
        if (is_object($this->connection) && method_exists($this->connection, 'getDatabase')) {
            try { $db = (string) $this->connection->getDatabase(); } catch (\Throwable $e) { $db = ''; }
        }
        if ($db === '') {
            try { $db = (string) (config('database.connections.tarantool.database') ?? ''); } catch (\Throwable $e) { $db = ''; }
        }
        if ($db === '' || str_starts_with($table, $db . '_')) {
            return $table;
        }
        return $db . '_' . $table;
    }
    public function getSpaceName(): string
    {
        return $this->spaceName($this->table);
    }
    protected function ensureSchema(): void
    {
        if ($this->schema !== []) {
            return;
        }

        $client = $this->connection->getTarantoolClient();
        $escaped = addslashes($this->table);
        $info = $client->evaluate("local f = box.space['{$escaped}']:format(); local t = {}; for _, field in ipairs(f) do t[#t+1] = field.name end; return t");
        $names = is_array($info) ? ($info[0] ?? $info) : [];

        if (is_array($names) && isset($names[0]) && is_array($names[0])) {
            $names = $names[0];
        }

        if (is_array($names) && $names !== []) {
            $this->schema = array_values(array_map('strval', $names));
        }
    }

    /**
     * Schema-only column check. No introspection, only $this->schema.
     */
    protected function hasColumn(string $column): bool
    {
        $this->ensureSchema();
        return in_array($this->unqualifiedColumn($column), $this->schema, true);
    }

    protected function freshTimestamp(): \Carbon\Carbon
    {
        return \Carbon\Carbon::now();
    }

    /**
     * Fill created_at / updated_at on create when the columns exist in schema
     * and the caller did not already provide them. Same Carbon instance for both.
     */
    protected function applyCreateTimestamps(array $attributes): array
    {
        $this->ensureSchema();
        $now = null;
        if ($this->hasColumn('created_at') && ! isset($attributes['created_at'])) {
            if ($now === null) {
                $now = $this->freshTimestamp();
            }
            $attributes['created_at'] = $now;
        }
        if ($this->hasColumn('updated_at') && ! isset($attributes['updated_at'])) {
            if ($now === null) {
                $now = $this->freshTimestamp();
            }
            $attributes['updated_at'] = $now;
        }
        return $attributes;
    }

    /**
     * Fill updated_at on update when the column exists in schema
     * and the caller did not already provide it.
     */
    protected function applyUpdateTimestamps(array $values): array
    {
        $this->ensureSchema();
        if ($this->hasColumn('updated_at') && ! isset($values['updated_at'])) {
            $values['updated_at'] = $this->freshTimestamp();
        }
        return $values;
    }

    public function getModel(): mixed
    {
        if ($this->modelClass !== null && class_exists($this->modelClass)) {
            return new $this->modelClass;
        }
        return new ReadOnlyRecord([]);
    }

    // --- Cast helpers ---

    protected function getCastType(string $column): ?string
    {
        if (! isset($this->casts[$column])) {
            return null;
        }
        $cast = trim((string) $this->casts[$column]);
        $pos = strpos($cast, ':');
        if ($pos !== false) {
            $cast = substr($cast, 0, $pos);
        }
        return strtolower($cast);
    }

    protected function getCastParams(string $column): ?string
    {
        if (! isset($this->casts[$column])) {
            return null;
        }
        $cast = (string) $this->casts[$column];
        $pos = strpos($cast, ':');
        if ($pos === false) {
            return null;
        }
        return substr($cast, $pos + 1);
    }

    protected function isDecimalCast(string $column): bool
    {
        return $this->getCastType($column) === 'decimal';
    }

    protected function decimalCastScale(string $column): ?int
    {
        if (! $this->isDecimalCast($column)) {
            return null;
        }
        $params = $this->getCastParams($column);
        if ($params === null || $params === '' || ! is_numeric($params)) {
            return null;
        }
        return (int) $params;
    }

    protected function isDateTimeCast(string $column): bool
    {
        return in_array($this->getCastType($column), ['datetime', 'immutable_datetime', 'timestamp', 'custom_datetime', 'date', 'immutable_date', 'custom_date'], true);
    }

    protected function isDateCast(string $column): bool
    {
        return in_array($this->getCastType($column), ['date', 'immutable_date', 'custom_date'], true);
    }

    protected function isArrayCast(string $column): bool
    {
        return in_array($this->getCastType($column), ['array', 'json', 'object', 'collection'], true);
    }

    protected function isIntCast(string $column): bool
    {
        return in_array($this->getCastType($column), ['int', 'integer'], true);
    }

    protected function isFloatCast(string $column): bool
    {
        return in_array($this->getCastType($column), ['float', 'double', 'real'], true);
    }

    protected function isBoolCast(string $column): bool
    {
        return in_array($this->getCastType($column), ['bool', 'boolean'], true);
    }

    protected function isStringCast(string $column): bool
    {
        return $this->getCastType($column) === 'string';
    }

    // FIX: the duplicate isDecimalObject() declaration was removed. Only this one remains.
    protected function isDecimalObject(mixed $value): bool
    {
        if (! is_object($value)) {
            return false;
        }
        if ($value instanceof Decimal) {
            return true;
        }
        $class = strtolower(get_class($value));
        if (! str_contains($class, 'decimal')) {
            return false;
        }
        return method_exists($value, '__toString') || method_exists($value, 'toString');
    }

    protected function decimalObjectToString(object $value): ?string
    {
        if (method_exists($value, '__toString')) {
            return (string) $value;
        }
        if (method_exists($value, 'toString')) {
            $s = $value->toString();
            return is_string($s) ? $s : (string) $s;
        }
        return null;
    }

    protected function isDateTimeString(string $value): bool
    {
        $s = trim($value);
        if ($s === '') {
            return false;
        }
        if (! preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/', $s)) {
            return false;
        }
        try {
            new \DateTimeImmutable($s);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected function normalizeValueForWrite(string $column, mixed $value): mixed
    {
        $column = $this->unqualifiedColumn($column);
        $cast = $this->casts[$column] ?? null;
        $castType = $cast !== null ? strtolower(trim(explode(':', (string) $cast)[0])) : null;
        $isDateCast = in_array($castType, ['datetime', 'immutable_datetime', 'timestamp', 'custom_datetime', 'date', 'immutable_date', 'custom_date'], true);

        // Only an explicit cast throws for int. No cast: pass the int to Tarantool
        // so Tarantool throws RequestFailed (expected datetime, got unsigned).
        if ($isDateCast) {
            if (is_int($value) || is_float($value)) {
                throw new \InvalidArgumentException("Datetime expects string 'Y-m-d H:i:s' or DateTime, got int/float '{$value}'. Int timestamps are not allowed.");
            }
            if (is_string($value) && $value !== '' && ctype_digit(trim($value))) {
                throw new \InvalidArgumentException("Datetime expects string 'Y-m-d H:i:s' or DateTime, got numeric string '{$value}'. Int timestamps are not allowed.");
            }
            if ($value instanceof \DateTimeInterface) {
                $dt = $value instanceof \DateTimeImmutable ? $value : new \DateTimeImmutable($value->format('Y-m-d H:i:s.u'), $value->getTimezone() ?: null);
                if (in_array($castType, ['date', 'immutable_date', 'custom_date'], true)) $dt = $dt->setTime(0, 0, 0, 0);
                return $dt;
            }
            if (is_string($value) && $value !== '') {
                try {
                    $dt = new \DateTimeImmutable($value);
                } catch (\Throwable $e) {
                    throw new \InvalidArgumentException("Datetime expects string 'Y-m-d H:i:s' or DateTime, got string '{$value}'.");
                }
                if (in_array($castType, ['date', 'immutable_date', 'custom_date'], true)) $dt = $dt->setTime(0, 0, 0, 0);
                return $dt;
            }
        }

        return $this->normalizeValueForWriteRest($column, $value);
    }

    // FIX: this method now exists inside the class that Pest loads.
    protected function normalizeValueForWriteRest(string $column, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        $cast = $this->getCastForColumn($column);
        $castBase = $cast !== null ? strtolower(explode(':', $cast, 2)[0]) : null;
        $castParam = $cast !== null && str_contains($cast, ':') ? explode(':', $cast, 2)[1] : null;

        if ($cast !== null) {
            // Decimal: send a Support\Decimal so the msgpack extension packs it as a real decimal.
            if ($castBase === 'decimal') {
                $str = $this->decimalToString($value);
                $dec = new Decimal($str);
                if ($castParam !== null && is_numeric($castParam)) {
                    return new Decimal($dec->toScale((int) $castParam));
                }
                return $dec;
            }

            if (in_array($castBase, ['datetime', 'immutable_datetime', 'immutable_date', 'date', 'custom_datetime', 'timestamp'], true)) {
                if (is_int($value) || is_float($value)) {
                    throw new \InvalidArgumentException("Tarantool datetime cast for [{$column}] rejects int/float, never treats it as timestamp.");
                }
                if (is_string($value) && is_numeric(trim($value))) {
                    throw new \InvalidArgumentException("Tarantool datetime cast for [{$column}] rejects numeric string, never treats it as timestamp.");
                }
                if ($value instanceof \DateTimeInterface) {
                    $dt = \DateTimeImmutable::createFromInterface($value);
                    if (in_array($castBase, ['date', 'immutable_date'], true)) {
                        $dt = $dt->setTime(0, 0, 0);
                    }
                    return $dt;
                }
                if (is_string($value)) {
                    try {
                        $dt = new \DateTimeImmutable($value);
                    } catch (\Throwable $e) {
                        throw new \InvalidArgumentException("Tarantool datetime cast for [{$column}] cannot parse string [{$value}].");
                    }
                    if (in_array($castBase, ['date', 'immutable_date'], true)) {
                        $dt = $dt->setTime(0, 0, 0);
                    }
                    return $dt;
                }
                throw new \InvalidArgumentException("Tarantool datetime cast for [{$column}] got unsupported type.");
            }

            if (in_array($castBase, ['int', 'integer'], true)) {
                if ($this->isDecimalObject($value)) {
                    return (int) (string) $value;
                }
                if (is_bool($value)) {
                    return $value ? 1 : 0;
                }
                if (is_numeric($value)) {
                    return (int) $value;
                }
                throw new \InvalidArgumentException("Tarantool int cast for [{$column}] got non-numeric value.");
            }

            if (in_array($castBase, ['float', 'double', 'real'], true)) {
                if ($this->isDecimalObject($value)) {
                    return (float) (string) $value;
                }
                if (is_bool($value)) {
                    return $value ? 1.0 : 0.0;
                }
                if (is_numeric($value)) {
                    return (float) $value;
                }
                throw new \InvalidArgumentException("Tarantool float cast for [{$column}] got non-numeric value.");
            }

            if (in_array($castBase, ['bool', 'boolean'], true)) {
                if (is_bool($value)) {
                    return $value;
                }
                if (is_int($value) || is_float($value)) {
                    return $value != 0;
                }
                if (is_string($value)) {
                    $lower = strtolower(trim($value));
                    if (in_array($lower, ['true', '1', 'yes', 'on'], true)) {
                        return true;
                    }
                    if (in_array($lower, ['false', '0', 'no', 'off', ''], true)) {
                        return false;
                    }
                }
                throw new \InvalidArgumentException("Tarantool bool cast for [{$column}] got unsupported value.");
            }

            if ($castBase === 'string') {
                if ($value instanceof \DateTimeInterface) {
                    return $value->format('Y-m-d H:i:s');
                }
                if (is_bool($value)) {
                    return $value ? '1' : '0';
                }
                if ($this->isDecimalObject($value)) {
                    return (string) $value;
                }
                if (is_array($value)) {
                    return json_encode($value);
                }
                return (string) $value;
            }

            if (in_array($castBase, ['array', 'json', 'object', 'collection'], true)) {
                if (is_array($value)) {
                    return $value;
                }
                if (is_string($value)) {
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                        return $decoded;
                    }
                    throw new \InvalidArgumentException("Tarantool array cast for [{$column}] got invalid JSON string.");
                }
                if (is_object($value)) {
                    return (array) $value;
                }
                return $value;
            }
        }

        // No cast: never invent a timestamp, never coerce strings/ints.
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        // Support\Decimal passes through untouched so Tarantool receives a decimal.
        if ($value instanceof Decimal) {
            return $value;
        }
        if ($this->isDecimalObject($value)) {
            $s = $this->decimalObjectToString($value);
            return $s === null ? $value : new Decimal($s);
        }

        return $value;
    }

    protected function getCastForColumn(string $column): ?string
    {
        if (isset($this->casts[$column])) {
            return (string) $this->casts[$column];
        }
        return null;
    }

    protected function decimalToString(mixed $value): string
    {
        if ($this->isDecimalObject($value)) {
            return (string) $this->decimalObjectToString($value);
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_int($value) || is_float($value) || is_string($value)) {
            if (is_string($value) && ! is_numeric(trim($value))) {
                throw new \InvalidArgumentException("Tarantool decimal cast got non-numeric string [{$value}].");
            }
            return (string) $value;
        }
        throw new \InvalidArgumentException('Tarantool decimal cast got unsupported type.');
    }

    protected function normalizeValueForRead(string $column, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        // Decimal on read must be string, never an object the caller has to import.
        if ($this->isDecimalObject($value)) {
            $str = $this->decimalObjectToString($value);
            if ($str === null) {
                return $value;
            }
            if ($this->isFloatCast($column)) {
                return (float) $str;
            }
            if ($this->isIntCast($column)) {
                return (int) $str;
            }
            $scale = $this->decimalCastScale($column);
            if ($this->isDecimalCast($column) && $scale !== null) {
                return (new Decimal($str))->toScale($scale);
            }
            return $str;
        }

        if ($this->isDecimalCast($column)) {
            if (is_numeric($value)) {
                $scale = $this->decimalCastScale($column);
                if ($scale !== null) {
                    return (new Decimal((string) $value))->toScale($scale);
                }
                return (string) $value;
            }
            return $value;
        }

        if ($this->isDateTimeCast($column)) {
            if ($value instanceof \DateTimeInterface) {
                $dt = $value instanceof \DateTimeImmutable ? $value : new \DateTimeImmutable($value->format('Y-m-d H:i:s.u'), $value->getTimezone() ?: null);
                if ($this->isDateCast($column)) {
                    $dt = $dt->setTime(0, 0, 0, 0);
                }
                return $dt;
            }
            if (is_string($value)) {
                if (strtolower($value) === 'null' || $value === '') {
                    return null;
                }
                $dt = new \DateTimeImmutable($value);
                if ($this->isDateCast($column)) {
                    $dt = $dt->setTime(0, 0, 0, 0);
                }
                return $dt;
            }
            if (is_int($value) || is_float($value)) {
                throw new \InvalidArgumentException(
                    "Field '{$column}' with datetime cast expects datetime, got int/float. Int timestamps are not allowed."
                );
            }
            return $value;
        }

        if ($this->isIntCast($column)) {
            if ($value instanceof \DateTimeInterface) {
                return $value->getTimestamp();
            }
            return (int) $value;
        }

        if ($this->isFloatCast($column)) {
            if ($value instanceof \DateTimeInterface) {
                return (float) $value->getTimestamp();
            }
            return (float) $value;
        }

        if ($this->isBoolCast($column)) {
            if (is_string($value)) {
                $lower = strtolower(trim($value));
                if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
                    return true;
                }
                if (in_array($lower, ['0', 'false', 'no', 'off', ''], true)) {
                    return false;
                }
            }
            return (bool) $value;
        }

        if ($this->isStringCast($column)) {
            if ($value instanceof \DateTimeInterface) {
                return $value->format('Y-m-d H:i:s');
            }
            if (is_array($value)) {
                return json_encode($value);
            }
            if (is_bool($value)) {
                return $value ? '1' : '0';
            }
            return (string) $value;
        }

        if ($this->isArrayCast($column)) {
            if (is_array($value)) {
                return $value;
            }
            if (is_string($value)) {
                $decoded = json_decode($value, true);
                if (json_last_error() === JSON_ERROR_NONE) {
                    return $decoded;
                }
                return $value;
            }
            if (is_object($value)) {
                $decoded = json_decode(json_encode($value), true);
                return is_array($decoded) ? $decoded : $value;
            }
            return $value;
        }

        // No cast: keep DateTime as DateTimeImmutable.
        if ($value instanceof \DateTimeInterface) {
            if ($value instanceof \DateTimeImmutable) {
                return $value;
            }
            return new \DateTimeImmutable($value->format('Y-m-d H:i:s.u'), $value->getTimezone() ?: null);
        }
        return $value;
    }

    /**
     * Set the maximum number of records to return.
     */
    public function limit(int $value)
    {
        $this->limit = $value;
        $this->hasExplicitLimit = true;
        return $this;
    }

    public function take(int $value)
    {
        return $this->limit($value);
    }

    public function offset(int $value)
    {
        $this->offset = $value;
        $this->hasExplicitOffset = true;
        return $this;
    }

    public function skip(int $value)
    {
        return $this->offset($value);
    }

    /**
     * Order by the index you're selecting on.
     * Normal select: $column MUST equal where() column.
     * Procedure: appended as order_by / order_dir to the same 1 map.
     */
    public function orderBy(string $column, string $direction = 'asc')
    {
        $direction = strtolower($direction);
        if (! in_array($direction, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException(
                "Tarantool strict standard enforced: orderBy() direction must be 'asc' or 'desc', got '{$direction}'."
            );
        }

        if ($this->orderBy !== null) {
            throw new \BadMethodCallException(
                "Tarantool strict standard enforced: Chaining multiple orderBy() calls is not allowed. " .
                "A query can order by a single index only."
            );
        }

        $this->orderBy = $column;
        $this->orderDirection = $direction;
        return $this;
    }

    public function orderByDesc(string $column)
    {
        return $this->orderBy($column, 'desc');
    }

    public function orderByAsc(string $column)
    {
        return $this->orderBy($column, 'asc');
    }

    public function find($_pk, $columns = ['*'])
    {
        throw new \BadMethodCallException(
            "The find() method is disabled." .
            "Use explicit query syntax instead: " . static::class . "::where(['{$this->primaryKey}' => \$_pk])->first()"
        );
    }

    /**
     * Get the first matching record.
     */
    public function first($columns = ['*'])
    {
        $this->ensureSchema();
        // Set directly, not via limit(), so it does not count as explicit slicing.
        if ($this->limit === null) {
            $this->limit = 1;
        }
        $this->isFirstCall = true;

        $results = $this->get($columns);
        if ($results instanceof \Illuminate\Support\Collection) {
            return $results->first();
        }
        return $results[0] ?? null;
    }

    /**
     * Set query constraints strictly using an associative array.
     * Every entry is stored as ['value' => ..., 'operator' => ...].
     */
    public function where($conditions)
    {
        $this->ensureSchema();
        if ($this->whereCalled) {
            throw new \BadMethodCallException(
                "Tarantool strict standard enforced: Chaining multiple where() calls is not allowed. " .
                "Pass all conditions inside a single associative array: User::where(['id' => 1, 'status' => 'active'])"
            );
        }

        if (! is_array($conditions)) {
            throw new \InvalidArgumentException(
                "Tarantool strict standard enforced: where() requires an associative array. " .
                "Use User::where(['id' => \$value]) instead of positional arguments."
            );
        }

        $this->whereCalled = true;

        $validOperators = ['>', '>=', '<', '<=', '='];

        foreach ($conditions as $column => $value) {
            $column = $this->unqualifiedColumn((string) $column);
            $operator = '=';

            if (is_array($value)) {
                $opKey = array_key_first($value);

                if ($opKey !== null && is_string($opKey) && in_array($opKey, $validOperators, true)) {
                    $operator = $opKey;
                    $value = $value[$opKey];
                }
                // Otherwise a list like [601, 603] for multi-ID - keep it whole.
                // get() delegates it to getByKeys(). update()/delete() still throw for it.
            }

            $this->wheres[$column] = [
                'value' => $value,
                'operator' => $operator,
            ];
        }

        return $this;
    }

    /**
     * Multi-ID helper for whereKey() / queue restoration.
     * where(['id' => [1,2]]) -> get() already handles this via getByKeys().
     */
    public function whereIn(string $column, array $values)
    {
        return $this->where([$column => array_values($values)]);
    }

    /**
     * STRICT: No fallback to primary index. Ever.
     */
    protected function assertIndexExists(string $column): void
    {
        $column = $this->unqualifiedColumn($column);
        if ($column === $this->primaryKey) {
            return;
        }

        $client = $this->connection->getTarantoolClient();

        $escapedTable = addslashes($this->table);
        $escapedColumn = addslashes($column);

        $info = $client->evaluate("return box.space['{$escapedTable}'].index['{$escapedColumn}'] ~= nil");
        $exists = is_array($info) ? ($info[0] ?? $info) : $info;

        if (! $exists) {
            throw new \RuntimeException(
                "Tarantool strict standard enforced: No index '{$column}' on space '{$this->table}'. " .
                "Builder will NOT fallback to primary index '{$this->primaryKey}'. " .
                "Add index '{$column}' on '{$this->table}' or use a procedure: " .
                "Model::call('procedure')->where(['{$column}' => \$value])->first(). " .
                "Tried: where(['{$column}' => ...])->get()/first()"
            );
        }
    }

    /**
     * First part type of an index: 'unsigned', 'string', etc. Null if unknown.
     */
    protected function getIndexPartType(string $column): ?string
    {
        $column = $this->unqualifiedColumn($column);
        $client = $this->connection->getTarantoolClient();
        $escapedTable = addslashes($this->table);

        $indexName = $column === $this->primaryKey ? 'primary' : addslashes($column);
        $info = $client->evaluate("local idx = box.space['{$escapedTable}'].index['{$indexName}']; if idx == nil then return nil end; return idx.parts[1].type");
        $type = is_array($info) ? ($info[0] ?? null) : $info;

        return is_string($type) ? $type : null;
    }

    /**
     * STRICT type check: don't let Tarantool give cryptic "expected unsigned".
     */
    protected function assertKeyType(string $column, mixed $value): void
    {
        if (! is_string($value) && ! is_int($value)) {
            return;
        }

        $type = $this->getIndexPartType($column);
        if ($type === null) {
            return;
        }

        $isUnsigned = in_array($type, ['unsigned', 'integer'], true);
        $isString = $type === 'string';

        if ($isUnsigned && is_string($value)) {
            throw new \InvalidArgumentException(
                "Tarantool strict standard enforced: Field '{$column}' on '{$this->table}' expects {$type} int, got string '{$value}'. " .
                "Cast to (int) before where(): where(['{$column}' => (int) \$value]). " .
                "Builder will not coerce string -> int."
            );
        }

        if ($isString && is_int($value)) {
            throw new \InvalidArgumentException(
                "Tarantool strict standard enforced: Field '{$column}' on '{$this->table}' expects string, got int {$value}. " .
                "Cast to (string) before where(): where(['{$column}' => (string) \$value])."
            );
        }
    }

    /**
     * Run the query and return a Collection of Models.
     */
    public function get($columns = ['*'])
    {
        $this->ensureSchema();
        // 1. Procedure path: call() -> where() -> get() / first()
        if ($this->procedure !== null) {
            $this->validateProcedure($this->procedure, 1);

            if (! $this->whereCalled) {
                throw new \RuntimeException(
                    'Tarantool strict standard enforced: call() requires where() after it. ' .
                    'Use call("proc")->where([...])->get().'
                );
            }

            $params = [];
            // FIX: wheres entries are ['value' => ..., 'operator' => ...].
            foreach ($this->wheres as $col => $cond) {
                $col = $this->unqualifiedColumn((string) $col);
                $value = $cond['value'];
                $op = $cond['operator'];

                if (in_array($col, ['limit', 'offset', 'order_by', 'order_dir'], true)) {
                    $params[$col] = $value;
                    continue;
                }
                if (! is_array($value)) {
                    $value = $this->normalizeValueForWrite($col, $value);
                }
                $params[$col] = $op !== '=' ? [$op => $value] : $value;
            }

            if (! isset($params['limit']) && $this->limit !== null) {
                $params['limit'] = $this->limit;
            }
            if (! isset($params['offset']) && $this->offset !== null) {
                $params['offset'] = $this->offset;
            }
            if ($this->orderBy !== null) {
                if (! isset($params['order_by'])) {
                    $params['order_by'] = $this->unqualifiedColumn($this->orderBy);
                }
                if (! isset($params['order_dir'])) {
                    $params['order_dir'] = strtolower($this->orderDirection);
                }
            }

            $client = $this->connection->getTarantoolClient();
            // FIX: pass the single map as the one argument: function(params).
            $result = $client->call($this->procedure, $params);

            // FIX: normalize the three shapes a procedure may return:
            //  - one map:            [ {..} ]
            //  - many maps (unpack): [ {..}, {..} ]
            //  - one list of maps:   [ [ {..}, {..} ] ]
            $rows = array_values(array_filter((array) $result, fn ($r) => $r !== null));
            if (
                count($rows) === 1
                && is_array($rows[0])
                && array_is_list($rows[0])
                && ($rows[0] === [] || is_array($rows[0][0]))
            ) {
                $rows = $rows[0];
            }

            $models = [];
            foreach ($rows as $row) {
                $models[] = $this->newRecordFromRow((array) $row);
            }

            return collect($models);
        }

        // 2. Normal path: requires exactly one indexed where()
        if (! $this->whereCalled || $this->wheres === []) {
            throw new \RuntimeException(
                'Tarantool strict standard enforced: Unbounded select is blocked. ' .
                'Use where([...])->get() with one indexed column, or call()->where()->get().'
            );
        }
        if (count($this->wheres) !== 1) {
            throw new \RuntimeException(
                'Tarantool strict standard enforced: Multiple where conditions are not supported for normal select, only one indexed where() condition. ' .
                'Got ' . count($this->wheres) . ' conditions.'
            );
        }

        // FIX: read value / operator from the stored structure.
        $column = $this->unqualifiedColumn((string) array_key_first($this->wheres));
        $cond = $this->wheres[array_key_first($this->wheres)];
        $operator = $cond['operator'];
        $value = $cond['value'];

        // 3. Validate orderBy: same column, asc or desc only.
        $orderColumn = $this->orderBy !== null ? $this->unqualifiedColumn($this->orderBy) : null;
        $orderDir = $this->orderBy !== null ? strtolower($this->orderDirection) : null;
        if ($orderColumn !== null && $orderColumn !== $column) {
            throw new \RuntimeException(
                "Tarantool orderBy() must match where() column. Got where [{$column}] and orderBy [{$orderColumn}]."
            );
        }

        // 2b. Multi-ID: list value with '=' -> delegate to getByKeys().
        // Same path as relations: one select per key, column allowlisted,
        // values as bound args, returns Collection.
        if (is_array($value)) {
            if ($operator !== '=' || ! array_is_list($value)) {
                throw new \RuntimeException(
                    "Tarantool strict standard enforced: Array value for where() must be a list of IDs with '=' operator."
                );
            }
            if ($value === []) {
                return collect([]);
            }
            $results = $this->getByKeys($column, array_values($value));
            if ($orderDir === 'desc') {
                $results = $results->reverse()->values();
            }
            $effOffset = $this->offset ?? 0;
            if ($effOffset !== 0 || $this->limit !== null) {
                $results = $results->slice($effOffset, $this->limit)->values();
            }
            if ($this->isFirstCall) {
                $results = $results->slice(0, 1)->values();
            }
            return $results;
        }

        // 4. Mismatched 4: range direction opposite to order direction.
        $isMismatched = ($orderDir !== null) && (
            ($operator === '>' && $orderDir === 'desc') ||
            ($operator === '>=' && $orderDir === 'desc') ||
            ($operator === '<' && $orderDir === 'asc') ||
            ($operator === '<=' && $orderDir === 'asc')
        );
        $hasSlicing = $this->limit !== null || $this->offset !== null;
        if ($isMismatched && $hasSlicing && ! $this->isFirstCall) {
            throw new \RuntimeException(
                "Tarantool unsupported: mismatched range [{$operator}] + order [{$orderDir}] with limit() or offset() is unsupported to slice. " .
                'Use matched order, or fetch without slicing and slice in PHP.'
            );
        }

        // 5. Default limit: exact on primary = 1, everything else = 1000.
        $effectiveLimit = $this->limit;
        if ($effectiveLimit === null) {
            $effectiveLimit = ($operator === '=' && $column === $this->primaryKey) ? 1 : 1000;
        }
        $effectiveOffset = $this->offset ?? 0;

        // 6. Build criteria.
        $this->assertIndexExists($column);
        $indexName = ($column === $this->primaryKey) ? 'primary' : $column;
        $normalized = $this->normalizeValueForWrite($column, $value);
        $this->assertKeyType($column, $normalized);

        $client = $this->connection->getTarantoolClient();
        $space = $client->getSpace($this->table);

        // FIX: use the instance "and*" methods. Criteria::index()/limit()/offset()
        // are static factories, so chaining them on an instance drops the key.
        $criteria = Criteria::key([$normalized])
            ->andIndex($indexName)
            ->andLimit($effectiveLimit)
            ->andOffset($effectiveOffset);

        // 7. Mismatched without slicing: fetch with the filter iterator, reverse in PHP.
        if ($isMismatched) {
            $reverseCriteria = match ($operator) {
                '>' => $criteria->andGtIterator(),
                '>=' => $criteria->andGeIterator(),
                '<' => $criteria->andLtIterator(),
                '<=' => $criteria->andLeIterator(),
                default => $criteria->andEqIterator(),
            };
            $reverseCriteria = $reverseCriteria->andLimit(1000)->andOffset(0);

            $result = $space->select($reverseCriteria);

            $rows = [];
            foreach ($result as $tuple) {
                $rows[] = $this->newRecordFromRow($tuple);
            }
            // FIX: reverse first, then take the first row for first().
            $rows = array_reverse($rows);
            if ($this->isFirstCall) {
                $rows = array_slice($rows, 0, 1);
            }
            // FIX: get() always returns a Collection, even for 1 row.
            return collect($rows);
        }

        // 8. Matched: = + asc = EQ, = + desc = REQ, > GT, >= GE, < LT, <= LE
        if ($orderDir === 'desc') {
            $criteria = match ($operator) {
                '<' => $criteria->andLtIterator(),
                '<=' => $criteria->andLeIterator(),
                default => $criteria->andReqIterator(),
            };
        } else {
            $criteria = match ($operator) {
                '>' => $criteria->andGtIterator(),
                '>=' => $criteria->andGeIterator(),
                '<' => $criteria->andLtIterator(),
                '<=' => $criteria->andLeIterator(),
                default => $criteria->andEqIterator(),
            };
        }

        $result = $space->select($criteria);
        $models = [];
        foreach ($result as $tuple) {
            $models[] = $this->newRecordFromRow($tuple);
        }

        // FIX: get() always returns a Collection, even for 1 row.
        return collect($models);
    }

    public function pluck(string $column, ?string $key = null): \Illuminate\Support\Collection
    {
        $rows = $this->get();

        if ($key === null) {
            return $rows->pluck($column);
        }

        return $rows->pluck($column, $key);
    }

    /**
     * Internal batch fetch for relations only. Not reachable via where().
     * Column is allowlisted against $schema and the index is checked first.
     * Uses the same select path that where()->get() uses, once per key.
     */

    public function getByKeys(string $column, array $keys): \Illuminate\Support\Collection
    {
        $column = $this->unqualifiedColumn($column);
        if (! in_array($column, $this->schema, true)) {
            throw new \RuntimeException("Column [{$column}] is not in schema for [{$this->table}].");
        }
        $keys = array_values(array_filter($keys, fn ($k) => $k !== null));
        if ($keys === []) return collect([]);
        $keys = array_values(array_unique($keys));
        $normalized = [];
        foreach ($keys as $k) $normalized[] = $this->normalizeValueForWrite($column, $k);
        $indexName = ($column === $this->primaryKey) ? 'primary' : $column;
        $this->assertIndexExists($column);
        $space = $this->connection->getTarantoolClient()->getSpace($this->table);
        $models = [];
        foreach ($normalized as $key) {
            $criteria = Criteria::key([$key])
                ->andIndex($indexName)
                ->andEqIterator()
                ->andLimit(1000);
            foreach ($space->select($criteria) as $tuple) {
                $models[] = $this->newRecordFromRow($tuple);
            }
        }
        return collect($models);
    }

    public function hydrate(array $items): \Illuminate\Database\Eloquent\Collection
    {
        $models = [];

        foreach ($items as $attributes) {
            $model = $this->getModel()->newInstance([], true);

            if (is_array($attributes) && $attributes !== [] && array_is_list($attributes)) {
                $assoc = [];
                foreach ($this->schema as $i => $col) {
                    $assoc[$col] = $attributes[$i] ?? null;
                }
                $attributes = $assoc;
            }

            $model->setRawAttributes((array) $attributes, true);
            $model->exists = true;

            if (property_exists($model, 'tarantoolFromBuilder')) {
                $model->tarantoolFromBuilder = true;
            }

            $models[] = $model;
        }

        return $this->getModel()->newCollection($models);
    }

    /**
     * Pick the stored procedure. Does NOT execute. Chain where() after it.
     */
    public function call(string $procedure)
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $procedure)) {
            throw new \InvalidArgumentException("Invalid procedure name: {$procedure}");
        }

        $this->procedure = $procedure;
        return $this;
    }

    /**
     * Validate that a procedure has the expected number of params.
     * Read (first/get): 1 map -> function(params)
     * Write (update): 2 maps -> function(search, updates)
     */
    protected function validateProcedure(string $procedure, int $expectedParams): void
    {
        if (isset(self::$procedureSignatureCache[$procedure])) {
            $cached = self::$procedureSignatureCache[$procedure];
            if ($cached['unknown'] ?? false) {
                return;
            }
            $actual = $cached['nparams'];
            $isVararg = $cached['isvararg'] ?? false;
            if ($isVararg) {
                return;
            }
            if ($actual !== $expectedParams) {
                throw new \RuntimeException($this->wrongProcedureFormatMessage($procedure, $expectedParams, $actual));
            }
            return;
        }

        $client = $this->connection->getTarantoolClient();

        $info = $client->evaluate("
            local name = '{$procedure}'
            -- 1. Global function defined in Lua file
            local f = _G[name]
            if f ~= nil then
                local ok, info = pcall(debug.getinfo, f, 'u')
                if ok and info ~= nil then
                    return {exists = true, nparams = info.nparams, isvararg = info.isvararg}
                end
            end
            -- 2. Stored function via box.schema.func.create({body=...})
            local t = box.space._func.index.name:get(name)
            if t == nil then return {exists = false} end
            local body = t[6] or t.body
            if body == nil or body == '' then return {exists = true, unknown = true} end
            local params_str = body:match('function%s*%(([^%)]*)%)')
            if params_str == nil then return {exists = true, unknown = true} end
            params_str = params_str:gsub('%s+', '')
            if params_str == '' then return {exists = true, nparams = 0, isvararg = false} end
            if params_str:find('%.%.%.') then return {exists = true, nparams = 0, isvararg = true} end
            local count = 1
            for _ in params_str:gmatch(',') do count = count + 1 end
            return {exists = true, nparams = count, isvararg = false}
        ");

        $data = [];
        if (is_array($info)) {
            $data = $info[0] ?? $info;
            if (! is_array($data)) {
                $data = [];
            }
        }

        if (($data['exists'] ?? false) === false) {
            throw new \RuntimeException("Stored procedure '{$procedure}' does not exist.");
        }

        if (! empty($data['unknown'])) {
            self::$procedureSignatureCache[$procedure] = ['unknown' => true];
            return;
        }

        $actual = (int) ($data['nparams'] ?? 0);
        $isVararg = ! empty($data['isvararg']);
        self::$procedureSignatureCache[$procedure] = ['nparams' => $actual, 'isvararg' => $isVararg];

        if ($isVararg) {
            return;
        }

        if ($actual !== $expectedParams) {
            throw new \RuntimeException($this->wrongProcedureFormatMessage($procedure, $expectedParams, $actual));
        }
    }

    protected function wrongProcedureFormatMessage(string $procedure, int $expected, int $actual): string
    {
        return "Stored procedure '{$procedure}' is in the wrong format. " .
            "Expected {$expected} param(s) but it was defined with {$actual}. " .
            ($expected === 1
                ? "For call->where->first() / get(), use: function(params)"
                : "For call->where->update(), use: function(search, updates)");
    }

    /**
     * Execute a strict exact-match update.
     * If call() was used: search+update procedure, 2 maps, returns record|null.
     * Otherwise: per-tuple update by primary key, returns bool.
     */
    public function update(array $values): mixed
    {
        $values = $this->applyUpdateTimestamps($values);

        // Procedure path: call -> where -> update()
        if ($this->procedure !== null) {
            $this->validateProcedure($this->procedure, 2);

            if (! $this->whereCalled) {
                throw new \RuntimeException(
                    "Tarantool strict standard enforced: call() requires where() after it. " .
                    "Use Model::call('procedure')->where([...])->update([...])"
                );
            }

            if ($values === []) {
                throw new \InvalidArgumentException("update() requires update values, e.g. update(['status' => 'assigned'])");
            }

            $searchParams = [];
            foreach ($this->wheres as $column => $cond) {
                $value = $cond['value'];
                $operator = $cond['operator'] ?? '=';
                if (! is_array($value)) {
                    $value = $this->normalizeValueForWrite((string) $column, $value);
                }
                $searchParams[$column] = $operator !== '=' ? [$operator => $value] : $value;
            }

            foreach ($values as $field => $v) {
                $values[$field] = $this->normalizeValueForWrite((string) $field, $v);
            }

            $client = $this->connection->getTarantoolClient();
            $response = $client->call($this->procedure, $searchParams, $values);

            if (! is_array($response) || $response === []) {
                return null;
            }

            $row = array_is_list($response) ? ($response[0] ?? null) : $response;

            if ($row === null) {
                return null;
            }
            if (! is_array($row)) {
                throw new \RuntimeException(
                    "Stored procedure '{$this->procedure}' must return just the map, e.g. {id=1, name='James', status='inactive'}. " .
                    "Got non-array return."
                );
            }
            if (array_is_list($row)) {
                throw new \RuntimeException(
                    "Stored procedure '{$this->procedure}' must return just the map, not a tuple. " .
                    "Do: return {id = updated[1], name = updated[2], status = updated[3]}. " .
                    "Do not: return space:update(...)"
                );
            }

            return $this->newRecordFromRow($row);
        }

        // Normal per-tuple update path
        if (empty($this->wheres)) {
            throw new \RuntimeException(
                "Tarantool strict standard enforced: Unbounded updates are strictly prohibited. " .
                "You must specify a where() condition targeting a single record."
            );
        }

        if (count($this->wheres) > 1) {
            throw new \RuntimeException(
                "Tarantool strict standard enforced: Multiple where conditions or chained criteria are strictly prohibited."
            );
        }

        $column = array_key_first($this->wheres);
        $condition = $this->wheres[$column];
        $operator = $condition['operator'];
        $whereValue = $condition['value'];

        if (is_array($whereValue)) {
            throw new \RuntimeException(
                "Tarantool strict standard enforced: Multi-ID / array-based lookups are strictly prohibited to prevent non-contiguous iteration."
            );
        }

        if ($operator !== '=') {
            throw new \RuntimeException(
                "Tarantool strict standard enforced: Updates can only be performed using exact-match equality (=). " .
                "Range operators (like '{$operator}') are restricted to select queries."
            );
        }

        $rawPk = $this->wheres[$this->primaryKey] ?? null;
        $_pk = $rawPk['value'] ?? null;

        if (! $_pk) {
            throw new \RuntimeException(
                "Tarantool update() requires an explicit primary key '{$this->primaryKey}' defined in the where clause. " .
                "Example: User::where(['id' => \$id])->update([...])"
            );
        }

        $_pk = (int) $_pk;

        $space = $this->connection->getTarantoolClient()->getSpace($this->table);

        $operations = null;
        foreach ($values as $fieldName => $value) {
            $value = $this->normalizeValueForWrite($fieldName, $value);
            $index = array_search($fieldName, $this->schema, true);
            if ($index === false) {
                throw new \InvalidArgumentException("Field '{$fieldName}' not found in explicit schema for table '{$this->table}'.");
            }

            if (! $operations) {
                $operations = Operations::set($index, $value);
            } else {
                $operations = $operations->andSet($index, $value);
            }
        }

        if ($operations) {
            $space->update([$_pk], $operations);
        }

        return true;
    }

    public function paginate(...$parameters)
    {
        throw new \BadMethodCallException(
            "Tarantool strict standard enforced: paginate() is not supported under zero-introspection NoSQL architecture."
        );
    }

    /**
     * Insert a new record using positional schema mapping.
     */
    public function create(array $attributes): mixed
    {
        $this->ensureSchema();
        $attributes = $this->applyCreateTimestamps($attributes);
        $space = $this->connection->getTarantoolClient()->getSpace($this->table);

        $tuple = [];
        foreach ($this->schema as $index => $fieldName) {
            $tuple[$index] = $this->normalizeValueForWrite($fieldName, $attributes[$fieldName] ?? null);
        }

        $response = $space->insert($tuple);

        // FIX: Space::insert() returns the inserted tuple itself ([1, 'a', ...]),
        // not a list of tuples. Support both shapes.
        if (is_object($response) && method_exists($response, 'getData')) {
            $response = $response->getData();
        }
        if (is_array($response) && isset($response[0]) && is_array($response[0])) {
            $insertedTuple = $response[0];
        } elseif (is_array($response) && $response !== []) {
            $insertedTuple = $response;
        } else {
            $insertedTuple = $tuple;
        }

        return $this->tupleToRow($insertedTuple);
    }

    /**
     * Delete a record directly using its primary key.
     * If call() was used: procedure delete, 1 map.
     * If deleted_at exists in schema: soft delete by setting deleted_at to now.
     */
    public function delete()
    {
        // Procedure path: call -> where -> delete()
        if ($this->procedure !== null) {
            $this->validateProcedure($this->procedure, 1);

            if (! $this->whereCalled) {
                throw new \RuntimeException(
                    "Tarantool strict standard enforced: call() requires where() after it. " .
                    "Use Model::call('procedure')->where([...])->delete()"
                );
            }

            $params = [];
            foreach ($this->wheres as $column => $cond) {
                $value = $cond['value'];
                $operator = $cond['operator'] ?? '=';
                if (! is_array($value)) {
                    $value = $this->normalizeValueForWrite((string) $column, $value);
                }
                $params[$column] = $operator !== '=' ? [$operator => $value] : $value;
            }

            $client = $this->connection->getTarantoolClient();
            $response = $client->call($this->procedure, $params);

            if (! is_array($response) || $response === []) {
                return null;
            }
            $row = array_is_list($response) ? $response[0] : $response;
            if (! is_array($row)) return $row;
            return $this->newRecordFromRow($row);
        }

        if (empty($this->wheres)) {
            throw new \RuntimeException(
                "Tarantool strict standard enforced: Unbounded deletes are strictly prohibited. " .
                "You must specify a where() condition targeting a primary key."
            );
        }

        $rawPk = $this->wheres[$this->primaryKey] ?? null;
        $operator = $rawPk['operator'] ?? '=';
        $_pk = $rawPk['value'] ?? null;

        if (is_array($_pk)) {
            throw new \RuntimeException(
                "Tarantool strict standard enforced: Multi-ID / array-based lookups are strictly prohibited to prevent non-contiguous iteration."
            );
        }

        if ($operator !== '=') {
            throw new \RuntimeException(
                "Tarantool delete() requires an exact-match primary key equality condition in the where() clause."
            );
        }

        if ($_pk === null || $_pk === '') {
            throw new \RuntimeException(
                "Tarantool delete() requires an exact-match primary key equality condition in the where() clause."
            );
        }

        $_pk = (int) $_pk;

        $space = $this->connection->getTarantoolClient()->getSpace($this->table);

        if ($this->hasColumn('deleted_at')) {
            $deletedAtIndex = array_search('deleted_at', $this->schema, true);
            if ($deletedAtIndex !== false) {
                $deletedAt = $this->normalizeValueForWrite('deleted_at', $this->freshTimestamp());
                $space->update([$_pk], Operations::set($deletedAtIndex, $deletedAt));
                return true;
            }
        }

        return $space->delete([$_pk]);
    }

    /**
     * Create the return record.
     * Accepts either an associative row (procedures) or a positional tuple (select/evaluate),
     * which is mapped through the explicit schema.
     * Values go through normalizeValueForRead so Decimal -> string, datetime -> DateTimeImmutable.
     */
    protected function newRecordFromRow(array $row): mixed
    {
        // FIX: select() returns positional tuples. Map them through the schema.
        if ($row !== [] && array_is_list($row) && $this->schema !== []) {
            $assoc = [];
            foreach ($this->schema as $i => $col) {
                $assoc[$col] = $row[$i] ?? null;
            }
            $row = $assoc;
        }

        foreach ($row as $field => $v) {
            $row[$field] = $this->normalizeValueForRead((string) $field, $v);
        }

        if ($this->modelClass !== null && class_exists($this->modelClass)) {
            $instance = new $this->modelClass;
            if ($instance instanceof \Illuminate\Database\Eloquent\Model) {
                $instance->setRawAttributes($row, true);
                $instance->exists = true;
                $instance->wasRecentlyCreated = false;
                if (method_exists($instance, 'setTarantoolFromBuilder')) {
                    $instance->setTarantoolFromBuilder(true);
                }
                return $instance;
            }
        }
        return new ReadOnlyRecord($row);
    }

    /**
     * Convert a raw numerical Tarantool tuple back into a record.
     */
    protected function tupleToRow(array $tuple): mixed
    {
        $row = [];
        foreach ($tuple as $index => $value) {
            if (! isset($this->schema[$index])) {
                throw new \OutOfBoundsException(
                    "Tarantool tuple index [{$index}] in table '{$this->table}' has no matching schema field name."
                );
            }
            $row[$this->schema[$index]] = $value;
        }

        return $this->newRecordFromRow($row);
    }
    public function insert(array $values)
    {
        if (isset($values[0]) && is_array($values[0])) {
            foreach ($values as $row) {
                $this->create($row);
            }

            return true;
        }

        $this->create($values);

        return true;
    }

    public function insertGetId(array $values, $sequence = null)
    {
        if (isset($values['uuid'])) {
            $this->create($values);

            return $values['uuid'];
        }

        if (! isset($values['id'])) {
            $values['id'] = $this->nextId();
        }

        $this->create($values);

        return $values['id'];
    }

    protected function nextId(): int
    {
        $client = $this->connection->getTarantoolClient();
        $escapedTable = addslashes($this->table);
        $info = $client->evaluate("local m = box.space['{$escapedTable}'].index.primary:max(); if m == nil then return nil end; return m[1]");
        $max = is_array($info) ? ($info[0] ?? null) : $info;

        if ($max === null) {
            return 1;
        }

        return (int) $max + 1;
    }

    public function lockForUpdate()
    {
        return $this;
    }

    public function sharedLock()
    {
        return $this->lockForUpdate();
    }
    public function withCount($relations, $callback = null)
    {
        // Tarantool has no sub-query counts - ignore for restoration
        return $this;
    }

    public function without($relations)
    {
        return $this;
    }

    public function withAggregate($relations, $column, $function = null)
    {
        return $this;
    }
    public function whereKey($ids)
    {
        $key = $this->primaryKey;

        if (! is_array($ids)) {
            $ids = [$ids];
        }

        if (count($ids) === 1) {
            return $this->where([$key => $ids[0]]);
        }

        return $this->whereIn($key, $ids);
    }

    public function whereKeyNot($ids)
    {
        $key = $this->primaryKey;

        if (! is_array($ids)) {
            $ids = [$ids];
        }

        if (count($ids) === 1) {
            return $this->where([$key => ['!=' => $ids[0]]]);
        }

        throw new \RuntimeException(
            "Tarantool strict standard enforced: whereKeyNot() with multiple IDs is not supported."
        );
    }
    public function firstOrFail($columns = ['*'])
    {
        $result = $this->first($columns);

        if ($result === null) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException('No item found');
        }

        if (is_array($result) && isset($this->model)) {
            return $this->model->newFromBuilder($result);
        }

        return $result;
    }

    public function findOrFail($id, $columns = ['*'])
    {
        $result = $this->find($id, $columns);

        if ($result === null) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException('No item found');
        }

        return $result;
    }

    public function sole($columns = ['*'])
    {
        $result = $this->first($columns);

        if ($result === null) {
            throw new \Illuminate\Database\Eloquent\ModelNotFoundException('No item found');
        }

        return $result;
    }

    protected $eagerLoad = [];

    public function getEagerLoads()
    {
        return $this->eagerLoad;
    }

    public function setEagerLoads(array $eagerLoad)
    {
        $this->eagerLoad = $eagerLoad;

        return $this;
    }

    public function with($relations)
    {
        if (is_string($relations)) {
            $relations = [$relations];
        }

        foreach ($relations as $key => $value) {
            $name = is_string($key) ? $key : $value;
            $this->eagerLoad[$name] = $value;
        }

        return $this;
    }

    public function newQueryWithoutRelationships()
    {
        return $this;
    }
    protected $scopes = [];

    public function withGlobalScope($identifier, $scope)
    {
        $this->scopes[$identifier] = $scope;

        return $this;
    }

    public function withGlobalScopes(array $scopes)
    {
        foreach ($scopes as $identifier => $scope) {
            $this->withGlobalScope($identifier, $scope);
        }

        return $this;
    }

    public function withoutGlobalScope($scope)
    {
        if (is_string($scope)) {
            unset($this->scopes[$scope]);
        }

        return $this;
    }

    public function withoutGlobalScopes($scopes = null)
    {
        if ($scopes === null) {
            $this->scopes = [];

            return $this;
        }

        foreach ((array) $scopes as $scope) {
            $this->withoutGlobalScope($scope);
        }

        return $this;
    }

    public function getScopes()
    {
        return $this->scopes;
    }
}