<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Validation;

use Illuminate\Support\Collection;
use Illuminate\Validation\DatabasePresenceVerifier as BaseDatabasePresenceVerifier;
use RuntimeException;
use Tarantool\Nosql\Traits\HasTarantool;
use Tarantool\Nosql\Eloquent\Model as TarantoolModel;
use Throwable;

class DatabasePresenceVerifier extends BaseDatabasePresenceVerifier
{
    /** @var array<string, class-string> stripped table => model class */
    protected array $modelMap = [];

    /** @var array<string, true> stripped table => known miss */
    protected array $notTarantool = [];

    protected bool $modelsDirScanned = false;

    public function getCount($collection, $column, $value, $excludeId = null, $idColumn = null, array $extra = [])
    {
        [$connection, $table] = $this->splitCollection($collection);

        // Explicit SQL connection: never use the Tarantool path.
        // Parent will use that connection's SQL builder.
        if ($connection !== null && $connection !== 'tarantool') {
            return parent::getCount($collection, $column, $value, $excludeId, $idColumn, $extra);
        }

        // Explicit Tarantool connection: must have a model.
        // Parent would call where($column, $value) positionally on the
        // Tarantool Builder, which only accepts where(['col' => $value]).
        // It would also chain a second where() and call count(), neither
        // of which the Tarantool Builder supports. Never delegate here.
        if ($connection === 'tarantool') {
            $model = $this->resolveModel($table);

            if ($model === null) {
                throw new RuntimeException(
                    "No Tarantool Model found for table '{$table}'. " .
                    "Put it in App\\Models extending Tarantool\\Nosql\\Eloquent\\Model, " .
                    "use HasTarantool, or call \$verifier->setModelForTable('{$table}', YourModel::class). " .
                    "If '{$table}' is a SQL table, qualify it: exists:mysql.{$table},{$column}."
                );
            }

            return $this->countViaModel($model, $column, $value, $excludeId, $idColumn, $extra);
        }

        // No connection prefix: try a Tarantool model first.
        $model = $this->resolveModel($table);

        if ($model !== null) {
            return $this->countViaModel($model, $column, $value, $excludeId, $idColumn, $extra);
        }

        $default = config('database.default');

        // No model and Tarantool is the default: this is a configuration
        // error, not a SQL query. Fail clearly instead of 500ing inside
        // the parent verifier.
        if ($default === 'tarantool') {
            throw new RuntimeException(
                "No Tarantool Model found for table '{$table}'. " .
                "Put it in App\\Models extending Tarantool\\Nosql\\Eloquent\\Model, " .
                "use HasTarantool, or call \$verifier->setModelForTable('{$table}', YourModel::class). " .
                "If '{$table}' is a SQL table, qualify it: exists:mysql.{$table},{$column}."
            );
        }

        // SQL default, no Tarantool model: qualify it so the parent does
        // not accidentally use the Tarantool default connection.
        $qualified = is_string($default) && $default !== '' ? "{$default}.{$table}" : $table;

        return parent::getCount($qualified, $column, $value, $excludeId, $idColumn, $extra);
    }

    public function getMultiCount($collection, $column, array $values, array $extra = [])
    {
        $result = [];

        foreach ($values as $value) {
            $result[$value] = $this->getCount($collection, $column, $value, null, null, $extra);
        }

        return $result;
    }

    public function setModelForTable(string $table, string $modelClass): void
    {
        $key = $this->strippedTable($table);
        $this->modelMap[$key] = $modelClass;
        unset($this->notTarantool[$key]);
    }

    public function setModelForTables(array $map): void
    {
        foreach ($map as $table => $modelClass) {
            $this->setModelForTable((string) $table, (string) $modelClass);
        }
    }

    protected function countViaModel(object $model, string $column, mixed $value, mixed $excludeId, ?string $idColumn, array $extra): int
    {
        $modelClass = $model::class;

        $rows = $modelClass::where([$column => $value])->limit(1000)->get();

        if ($rows instanceof Collection) {
            $rows = $rows->all();
        }

        if (! is_array($rows)) {
            $rows = iterator_to_array($rows);
        }

        if ($extra !== []) {
            $rows = array_filter($rows, function ($row) use ($extra) {
                foreach ($extra as $key => $extraValue) {
                    if ($this->rowValue($row, (string) $key) != $extraValue) {
                        return false;
                    }
                }

                return true;
            });
        }

        if ($excludeId !== null) {
            $idCol = $idColumn ?? 'id';

            $rows = array_filter($rows, function ($row) use ($idCol, $excludeId) {
                return $this->rowValue($row, $idCol) != $excludeId;
            });
        }

        return count($rows);
    }

    protected function resolveModel(string $table): ?object
    {
        $key = $this->strippedTable($table);

        if (isset($this->modelMap[$key])) {
            try {
                return new $this->modelMap[$key]();
            } catch (Throwable) {
                return null;
            }
        }

        if (isset($this->notTarantool[$key])) {
            return null;
        }

        $found = $this->discoverFromLoadedClasses($table)
            ?? $this->discoverFromModelsDirectory($table);

        if ($found !== null) {
            return $found;
        }

        $this->notTarantool[$key] = true;

        return null;
    }

    protected function discoverFromLoadedClasses(string $table): ?object
    {
        $wanted = $this->strippedTable($table);
        $found = null;

        foreach (get_declared_classes() as $class) {
            if (! $this->isTarantoolModel($class)) {
                continue;
            }

            try {
                $instance = new $class();
                $modelTable = $instance->getTable();
            } catch (Throwable) {
                continue;
            }

            $key = $this->strippedTable((string) $modelTable);
            $this->modelMap[$key] ??= $class;

            if ($key === $wanted && $found === null) {
                $found = $instance;
            }
        }

        return $found;
    }

    protected function discoverFromModelsDirectory(string $table): ?object
    {
        if ($this->modelsDirScanned) {
            return null;
        }

        $this->modelsDirScanned = true;

        if (! function_exists('app_path')) {
            return null;
        }

        try {
            $dir = app_path('Models');
        } catch (Throwable) {
            return null;
        }

        if (! is_dir($dir)) {
            return null;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace($dir . DIRECTORY_SEPARATOR, '', $file->getPathname());
            $class = 'App\\Models\\' . str_replace(
                [DIRECTORY_SEPARATOR, '.php'],
                ['\\', ''],
                $relative
            );

            if (! class_exists($class)) {
                continue;
            }

            if (! $this->isTarantoolModel($class)) {
                continue;
            }

            try {
                $instance = new $class();
                $modelTable = $instance->getTable();
            } catch (Throwable) {
                continue;
            }

            $key = $this->strippedTable((string) $modelTable);
            $this->modelMap[$key] ??= $class;
        }

        $key = $this->strippedTable($table);

        if (! isset($this->modelMap[$key])) {
            return null;
        }

        try {
            return new $this->modelMap[$key]();
        } catch (Throwable) {
            return null;
        }
    }

    protected function classMatchesTable(string $class, string $table): bool
    {
        if (! $this->isTarantoolModel($class)) {
            return false;
        }

        try {
            $instance = new $class();

            return $this->strippedTable((string) $instance->getTable()) === $this->strippedTable($table);
        } catch (Throwable) {
            return false;
        }
    }

    protected function isTarantoolModel(string $class): bool
    {
        if (! class_exists($class)) {
            return false;
        }

        $ref = new \ReflectionClass($class);

        if ($ref->isAbstract() || $ref->isInterface()) {
            return false;
        }

        if (is_subclass_of($class, TarantoolModel::class)) {
            return true;
        }

        if (function_exists('class_uses_recursive')) {
            $traits = class_uses_recursive($class);
        } else {
            $traits = class_uses($class) ?: [];
        }

        return in_array(HasTarantool::class, $traits, true);
    }

    protected function splitCollection(string $collection): array
    {
        if (str_contains($collection, '.')) {
            [$connection, $table] = explode('.', $collection, 2);

            return [$connection, $table];
        }

        return [null, $collection];
    }

    protected function strippedTable(string $table): string
    {
        $database = $this->tarantoolDatabase();

        if ($database === null || $database === '') {
            return $table;
        }

        if ($table === $database) {
            return $table;
        }

        $prefix = $database . '_';

        if (str_starts_with($table, $prefix)) {
            return substr($table, strlen($prefix));
        }

        return $table;
    }

    protected function tarantoolDatabase(): ?string
    {
        $db = config('database.connections.tarantool.database');

        if (is_string($db) && $db !== '') {
            return $db;
        }

        $db = config('tarantool.database');

        if (is_string($db) && $db !== '') {
            return $db;
        }

        return null;
    }

    protected function rowValue(mixed $row, string $column): mixed
    {
        if (is_array($row)) {
            return $row[$column] ?? null;
        }

        if (is_object($row)) {
            if (method_exists($row, 'getAttribute')) {
                return $row->getAttribute($column);
            }

            return $row->{$column} ?? null;
        }

        return null;
    }
}