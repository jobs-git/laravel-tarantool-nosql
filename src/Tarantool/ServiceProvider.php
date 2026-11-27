<?php

namespace Tarantool\Nosql;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Tarantool\Nosql\Console\Commands\Migrate;
use Tarantool\Nosql\Queue\DatabaseConnector;
use Tarantool\Nosql\Queue\DatabaseFailedJobProvider;
use Tarantool\Nosql\Support\ModelResolver;
use Tarantool\Nosql\Validation\DatabasePresenceVerifier;

class ServiceProvider extends BaseServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../../config/tarantool.php',
            'tarantool'
        );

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

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../../config/tarantool.php' => config_path('tarantool.php'),
            ], 'tarantool-config');

            $this->commands([
                Migrate::class,
            ]);
        }
    }
}