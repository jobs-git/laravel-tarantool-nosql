<?php

namespace Tarantool\Nosql;

use Illuminate\Queue\DatabaseQueue as LaravelDatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Tarantool\Nosql\Console\Commands\Migrate;
use Tarantool\Nosql\Queue\DatabaseQueue as TarantoolDatabaseQueue;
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
        // Use the $config Laravel passes in, not the global database queue config.
        $this->app['queue']->extend('database', function ($app, $config) {
            $connectionName = $config['connection'] ?? config('database.default');
            $connection = $app['db']->connection($connectionName);

            if ($connection instanceof Connection) {
                return new TarantoolDatabaseQueue(
                    $connection,
                    $config['table'] ?? 'jobs',
                    $config['queue'] ?? 'default',
                    $config['retry_after'] ?? 90,
                    $config['after_commit'] ?? false,
                    $config['model'] ?? null
                );
            }

            return new LaravelDatabaseQueue(
                $connection,
                $config['table'] ?? 'jobs',
                $config['queue'] ?? 'default',
                $config['retry_after'] ?? 90,
                $config['after_commit'] ?? false
            );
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