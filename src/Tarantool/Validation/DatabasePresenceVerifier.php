<?php

namespace Tarantool\Nosql\Validation;

use Illuminate\Validation\DatabasePresenceVerifier as BaseDatabasePresenceVerifier;
use Tarantool\Nosql\Eloquent\Model as TarantoolModel;

class DatabasePresenceVerifier extends BaseDatabasePresenceVerifier
{
    /**
     * table name => Model class. Filled automatically by discovery.
     * Optional manual override: setModelForTable() / setModelMap().
     */
    protected array $modelMap = [];

    /** Tables we already searched for and found nothing (avoids rescanning). */
    protected array $notTarantool = [];

    protected bool $modelsDirScanned = false;

    public function setModelForTable(string $table, string $modelClass): static
    {
        $this->modelMap[$table] = $modelClass;
        unset($this->notTarantool[$table]);

        return $this;
    }

    public function setModelMap(array $map): static
    {
        $this->modelMap = $map;
        $this->notTarantool = [];

        return $this;
    }

    public function getCount($collection, $column, $value, $excludeId = null, $idColumn = null, array $extra = [])
    {
        $model = $this->resolveModel($collection);

        // Not a Tarantool table: let Laravel's normal SQL verifier handle it.
        if ($model === null) {
            return parent::getCount($collection, $column, $value, $excludeId, $idColumn, $extra);
        }

        $modelClass = get_class($model);

        // IMPORTANT: go through Model::__callStatic -> Tarantool Builder.
        // Never $model->newQuery(): that returns Laravel's SQL Eloquent builder.
        // Single where() only (strict standard), explicit limit so a unique check
        // with an excluded id can still see a second duplicate.
        $rows = $modelClass::where([$column => $value])->limit(1000)->get();

        if ($rows instanceof \Illuminate\Support\Collection) {
            $rows = $rows->all();
        }
        $rows = array_values((array) $rows);

        // Extra conditions filtered in PHP - Builder forbids a 2nd where().
        foreach ($extra as $key => $extraValue) {
            $rows = array_filter($rows, function ($row) use ($key, $extraValue) {
                $rowValue = $this->rowValue($row, $key);

                if ($extraValue === 'NULL') {
                    return is_null($rowValue);
                }

                if ($extraValue === 'NOT_NULL') {
                    return !is_null($rowValue);
                }

                return (string) $rowValue === (string) $extraValue;
            });
        }

        if (is_null($excludeId) || $excludeId === 'NULL') {
            return count($rows);
        }

        $rows = array_filter($rows, function ($row) use ($idColumn, $excludeId) {
            $rowId = $this->rowValue($row, $idColumn ?: 'id');

            return (string) $rowId !== (string) $excludeId;
        });

        return count($rows);
    }

    public function getMultiCount($collection, $column, array $values, array $extra = [])
    {
        if ($this->resolveModel($collection) === null) {
            return parent::getMultiCount($collection, $column, $values, $extra);
        }

        $count = 0;

        foreach ($values as $value) {
            $count += $this->getCount($collection, $column, $value, null, null, $extra);
        }

        return $count;
    }

    /**
     * Returns the Tarantool model for a table / class, or null if it is not a Tarantool table.
     * Order: explicit map -> already loaded classes -> scan app/Models.
     */
    protected function resolveModel($collection): ?TarantoolModel
    {
        if (! is_string($collection) || $collection === '') {
            return null;
        }

        // 1. $collection is already a Model class
        if (class_exists($collection) && is_subclass_of($collection, TarantoolModel::class)) {
            return new $collection();
        }

        // 2. Known (manual or previously discovered)
        if (isset($this->modelMap[$collection])) {
            $class = $this->modelMap[$collection];

            return new $class();
        }

        if (isset($this->notTarantool[$collection])) {
            return null;
        }

        // 3. Discovery
        $class = $this->discoverFromLoadedClasses($collection)
            ?? $this->discoverFromModelsDirectory($collection);

        if ($class === null) {
            $this->notTarantool[$collection] = true;

            return null;
        }

        $this->modelMap[$collection] = $class;

        return new $class();
    }

    protected function discoverFromLoadedClasses(string $table): ?string
    {
        foreach (get_declared_classes() as $class) {
            if ($this->classMatchesTable($class, $table)) {
                return $class;
            }
        }

        return null;
    }

    protected function discoverFromModelsDirectory(string $table): ?string
    {
        if ($this->modelsDirScanned || ! function_exists('app_path')) {
            return null;
        }

        $dir = app_path('Models');

        if (! is_dir($dir)) {
            $this->modelsDirScanned = true;

            return null;
        }

        $this->modelsDirScanned = true;

        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), strlen($dir) + 1, -4);
            $class = 'App\\Models\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);

            // class_exists() triggers the autoloader, so the class becomes "declared".
            if (class_exists($class) && $this->classMatchesTable($class, $table)) {
                return $class;
            }
        }

        return null;
    }

    protected function classMatchesTable(string $class, string $table): bool
    {
        if (! is_subclass_of($class, TarantoolModel::class)) {
            return false;
        }

        $reflection = new \ReflectionClass($class);

        if ($reflection->isAbstract()) {
            return false;
        }

        return (new $class())->getTable() === $table;
    }

    protected function modelForTable($collection): TarantoolModel
    {
        $model = $this->resolveModel($collection);

        if ($model === null) {
            throw new \InvalidArgumentException(
                "No Tarantool Model found for table '{$collection}'. " .
                "Put it in app/Models extending Tarantool\\Nosql\\Eloquent\\Model, " .
                "or call \$verifier->setModelForTable('{$collection}', YourModel::class)."
            );
        }

        return $model;
    }

    protected function rowValue($row, $key)
    {
        if (is_array($row)) {
            return $row[$key] ?? null;
        }

        if (method_exists($row, 'getAttribute')) {
            return $row->getAttribute($key);
        }

        return $row->{$key} ?? null;
    }
}