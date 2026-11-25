<?php

namespace Tarantool\Nosql;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider as BaseServiceProvider;
use Tarantool\Nosql\Console\Commands\Migrate;

class ServiceProvider extends BaseServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(
            __DIR__ . '/../../config/tarantool.php',
            'tarantool'
        );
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