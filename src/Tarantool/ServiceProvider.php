<?php

namespace Tarantool\Nosql;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Tarantool\Nosql\Console\Commands\Migrate;
use Tarantool\Nosql\Queue\DatabaseConnector;
use Tarantool\Nosql\Queue\DatabaseFailedJobProvider;
use Tarantool\Nosql\Support\ModelResolver;
use Tarantool\Nosql\Validation\DatabasePresenceVerifier;
use Tarantool\Nosql\Models\PersonalAccessToken;
use Tarantool\Nosql\Concerns\ChecksLevel;
use Tarantool\Nosql\Migrations\Repository;

class ServiceProvider extends BaseServiceProvider
{
    use ChecksLevel;
    protected function assertLevelSupportsConfiguredFeatures(): void
    {
        if ($this->levelAtLeast('full')) {
            return;
        }

        // Same trigger bootSanctum() uses.
        if ($this->resolveAuthGuard() === 'sanctum') {
            throw new \RuntimeException(
                'AUTH_GUARD=sanctum needs DB_CONNECTION_LEVEL=full (current: basic). ' .
                'Set DB_CONNECTION_LEVEL=full or change the auth guard.'
            );
        }

        // Database queue on a Tarantool connection.
        $queueName = config('queue.default');
        if (config("queue.connections.{$queueName}.driver") === 'database') {
            $dbName = config("queue.connections.{$queueName}.connection") ?? config('database.default');

            if (config("database.connections.{$dbName}.driver") === 'tarantool') {
                throw new \RuntimeException(
                    "Queue connection '{$queueName}' uses the database driver on Tarantool, " .
                    'which needs DB_CONNECTION_LEVEL=full (current: basic).'
                );
            }
        }

        // Failed-jobs provider on a Tarantool connection.
        $failed = config('queue.failed');
        if (is_array($failed) && ($failed['driver'] ?? null) !== 'null') {
            $dbName = $failed['database'] ?? config('database.default');

            if (config("database.connections.{$dbName}.driver") === 'tarantool') {
                throw new \RuntimeException(
                    "Failed jobs are stored in Tarantool connection '{$dbName}', " .
                    'which needs DB_CONNECTION_LEVEL=full (current: basic).'
                );
            }
        }
    }
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../../config/tarantool.php',
            'tarantool'
        );
        if ($this->levelAtLeast('full')) {
            // Laravel builds its validator Factory from the 'validation.presence' binding,
            // so extending it covers $request->validate(), Validator::make() and FormRequests.
            // Models are auto-discovered; tables with no Tarantool model fall back to the SQL verifier.
            $this->app->extend('validation.presence', function ($verifier, $app) {
                return new DatabasePresenceVerifier($app['db']);
            });

            // queue.failer is a provider instance, not a manager, so it has no extend() method.
            // Extend the binding itself. Return the Tarantool failer only when the
            // failed-jobs connection is Tarantool, otherwise return the original failer.
            $this->app->extend('queue.failer', function ($failer, $app) {
                $failed = $app['config']['queue.failed'] ?? [];
                $connectionName = $failed['database'] ?? $app['config']['database.default'];

                try {
                    $connection = $app['db']->connection($connectionName);
                } catch (\Throwable $e) {
                    return $failer;
                }

                if ($connection instanceof Connection) {
                    return new DatabaseFailedJobProvider(
                        new ModelResolver,
                        $failed['table'] ?? 'failed_jobs'
                    );
                }

                return $failer;
            });
        }

    }

    public function boot()
    {
        $packageDatabasePath = __DIR__ . '/../../config/database.php';

        if (file_exists($packageDatabasePath)) {
            $packageDatabase = require $packageDatabasePath;

            if (config('database.default') === null && isset($packageDatabase['default'])) {
                config()->set('database.default', $packageDatabase['default']);
            }

            foreach ($packageDatabase['connections'] ?? [] as $name => $connection) {
                if (config("database.connections.{$name}") === null) {
                    config()->set("database.connections.{$name}", $connection);
                }
            }
        }

        $packageConfig = config('tarantool', []);
        $existingTarantool = config('database.connections.tarantool', []);

        $mergedTarantool = array_merge($packageConfig, $existingTarantool);
        $mergedTarantool['driver'] = 'tarantool';

        config()->set('database.connections.tarantool', $mergedTarantool);
        config()->set('tarantool', $mergedTarantool);

        DB::extend('tarantool', function ($config, $name) {
            $config['name'] = $name;
            return new Connection($config, $name);
        });

        $this->bootMigrationRepository();

        if (! $this->shouldSkipLevelAssertion()) {
            $this->assertLevelSupportsConfiguredFeatures();
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../config/tarantool.php' => config_path('tarantool.php'),
            ], 'tarantool-config');

            $this->commands([
                Migrate::class,
            ]);
        }

        if ($this->levelAtLeast('full')) {
            // Queue must be after DB::extend, so the Tarantool driver exists
            // when the queue tries to resolve its connection.
            // QueueManager calls this resolver with 0 args, it must return a Connector.
            // Connector::connect($config) is the one that gets $config.
            $this->app['queue']->extend('database', function () {
                return new DatabaseConnector($this->app['db']);
            });

            // If the validator factory was already built before this provider booted,
            // swap the verifier on the live instance too.
            if ($this->app->resolved('validator')) {
                $this->app['validator']->setPresenceVerifier($this->app['validation.presence']);
            }

            $this->bootSanctum();
        }
    }

    protected function bootMigrationRepository(): void
    {
        $this->app->extend('migration.repository', function ($repository, $app) {
            $migrations = $app['config']['database.migrations'];
            $table = is_array($migrations)
                ? ($migrations['table'] ?? 'migrations')
                : ($migrations ?? 'migrations');

            return new Repository($app['db'], $table);
        });
    }

    protected function bootSanctum(): void
    {
        $guard = $this->resolveAuthGuard();

        if ($guard !== 'sanctum') {
            return;
        }

        if (! class_exists(\Laravel\Sanctum\Sanctum::class)) {
            throw new \RuntimeException(
                'AUTH_GUARD=sanctum but laravel/sanctum is not installed. ' .
                'Install laravel/sanctum or set AUTH_GUARD=web to disable Sanctum.'
            );
        }

        \Laravel\Sanctum\Sanctum::usePersonalAccessTokenModel(
            PersonalAccessToken::class
        );

        \Illuminate\Support\Facades\Auth::viaRequest('sanctum', function ($request) {
            $token = $request->bearerToken();

            if (! $token) {
                return null;
            }

            $accessToken = PersonalAccessToken::findToken($token);

            if (! $accessToken) {
                return null;
            }

            if ($accessToken['expires_at'] !== null && $accessToken['expires_at'] < now()) {
                return null;
            }

            $userClass = $accessToken['tokenable_type'];
            $user = $userClass::where(['id' => (int) $accessToken['tokenable_id']])->first();

            if (! $user) {
                return null;
            }

            $user->withAccessToken($accessToken);

            return $user;
        });
    }

    protected function resolveAuthGuard(): mixed
    {
        // 1. Config, works with array (package tests) or Repository (real app).
        try {
            $config = app('config');

            if (is_array($config)) {
                $fromConfig = $config['auth']['defaults']['guard'] ?? null;

                if ($fromConfig !== null) {
                    return $fromConfig;
                }
            } elseif (is_object($config) && method_exists($config, 'get')) {
                $fromConfig = $config->get('auth.defaults.guard');

                if ($fromConfig !== null) {
                    return $fromConfig;
                }
            }
        } catch (\Throwable $e) {
            // Fall through to env.
        }

        // 2. Env, what AUTH_GUARD actually is in a real app.
        $env = $_ENV['AUTH_GUARD'] ?? $_SERVER['AUTH_GUARD'] ?? getenv('AUTH_GUARD');

        if ($env === false) {
            return null;
        }

        return $env;
    }
    protected function shouldSkipLevelAssertion(): bool
    {
        if (! $this->app->runningInConsole()) {
            return false;
        }

        $command = $_SERVER['argv'][1] ?? '';

        return in_array($command, [
            'tarantool:migrate',
            'package:discover',
            'config:cache',
            'config:clear',
            'optimize:clear',
            'list',
            'help',
            'migrate',
            'migrate:fresh',
            'migrate:install',
            'migrate:refresh',
            'migrate:reset',
            'migrate:rollback',
            'migrate:status',
            'db:wipe',
        ], true);
    }
}