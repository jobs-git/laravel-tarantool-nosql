<?php

declare(strict_types=1);

namespace Tarantool\Nosql\Support;

use Tarantool\Nosql\Eloquent\Model as TarantoolModel;
use Throwable;

/**
 * Finds the user's Tarantool Model for a given table name, with no configuration.
 *
 * Same discovery the presence verifier uses:
 *   1. an explicit mapping (setModelForTable)
 *   2. already-loaded classes that extend Eloquent\Model
 *   3. a scan of app/Models
 *   4. shipped package model (Tarantool\Nosql\Model\Job / FailedJob) if no user model found
 *
 * Tables are compared with the database prefix stripped, so 'jobs' and 'app_jobs'
 * match the same Model.
 */
class ModelResolver
{
    /** @var array<string, class-string> stripped table => model class */
    protected array $modelMap = [];

    /** @var array<string, true> stripped table => known miss */
    protected array $misses = [];

    protected bool $modelsDirScanned = false;

    public function setModelForTable(string $table, string $modelClass): void
    {
        $key = $this->strippedTable($table);
        $this->modelMap[$key] = $modelClass;
        unset($this->misses[$key]);
    }

    /**
     * @return class-string|null
     */
    public function resolve(string $table): ?string
    {
        $key = $this->strippedTable($table);

        if (isset($this->modelMap[$key])) {
            return $this->modelMap[$key];
        }

        if (isset($this->misses[$key])) {
            return null;
        }

        $this->discoverFromLoadedClasses();

        if (! isset($this->modelMap[$key])) {
            $this->discoverFromModelsDirectory();
        }

        if (isset($this->modelMap[$key])) {
            return $this->modelMap[$key];
        }

        // No user model found - fall back to the shipped package model.
        $shipped = $this->shippedModelForTable($key);

        if ($shipped !== null) {
            return $shipped;
        }

        $this->misses[$key] = true;

        return null;
    }

    /**
     * Shipped default for a queue table. Returns null for all other tables.
     *
     * @return class-string|null
     */
    protected function shippedModelForTable(string $key): ?string
    {
        return match ($key) {
            'jobs' => class_exists(\Tarantool\Nosql\Models\Job::class)
                ? \Tarantool\Nosql\Models\Job::class
                : null,
            'failed_jobs' => class_exists(\Tarantool\Nosql\Models\FailedJob::class)
                ? \Tarantool\Nosql\Models\FailedJob::class
                : null,
            'personal_access_tokens' => class_exists(\Tarantool\Nosql\Models\PersonalAccessToken::class)
                ? \Tarantool\Nosql\Models\PersonalAccessToken::class
                : null,
            default => null,
        };
    }

    protected function discoverFromLoadedClasses(): void
    {
        foreach (get_declared_classes() as $class) {
            $this->register($class);
        }
    }

    protected function discoverFromModelsDirectory(): void
    {
        if ($this->modelsDirScanned) {
            return;
        }

        $this->modelsDirScanned = true;

        if (! function_exists('app_path')) {
            return;
        }

        try {
            $dir = app_path('Models');
        } catch (Throwable) {
            return;
        }

        if (! is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace($dir . DIRECTORY_SEPARATOR, '', $file->getPathname());
            $class = 'App\\Models\\' . str_replace([DIRECTORY_SEPARATOR, '.php'], ['\\', ''], $relative);

            $this->register($class);
        }
    }

    protected function register(string $class): void
    {
        // Skip package models. The shipped Job / FailedJob in
        // Tarantool\Nosql\Model\ must not be registered via discovery,
        // otherwise it would win via ??= and shadow App\Models\Job.
        // Shipped models are only returned via shippedModelForTable()
        // when no user model was found.
        if (str_starts_with($class, 'Tarantool\\Nosql\\')) {
            return;
        }

        if (! $this->isTarantoolModel($class)) {
            return;
        }

        try {
            $table = (new $class())->getTable();
        } catch (Throwable) {
            return;
        }

        $this->modelMap[$this->strippedTable((string) $table)] ??= $class;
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

        // Single rule: must extend Tarantool Model. No HasTarantool trait check.
        return is_subclass_of($class, TarantoolModel::class);
    }

    protected function strippedTable(string $table): string
    {
        $database = $this->tarantoolDatabase();

        if ($database === null || $database === '' || $table === $database) {
            return $table;
        }

        $prefix = $database . '_';

        return str_starts_with($table, $prefix) ? substr($table, strlen($prefix)) : $table;
    }

    protected function tarantoolDatabase(): ?string
    {
        foreach (['database.connections.tarantool.database', 'tarantool.database'] as $key) {
            $db = config($key);

            if (is_string($db) && $db !== '') {
                return $db;
            }
        }

        return null;
    }
}