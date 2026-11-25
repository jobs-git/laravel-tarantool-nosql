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
        $packageConfig = config('tarantool', []);
        $existingConfig = config('database.connections.tarantool', []);

        $merged = array_merge($packageConfig, $existingConfig);

        if (empty($merged['database']) && !empty(env('DB_DATABASE'))) {
            $merged['database'] = env('DB_DATABASE');
        }
        if (empty($merged['host']) && !empty(env('DB_HOST'))) {
            $merged['host'] = env('DB_HOST');
        }
        if (empty($merged['port']) && !empty(env('DB_PORT'))) {
            $merged['port'] = (int) env('DB_PORT');
        }
        if (empty($merged['username']) && !empty(env('DB_USERNAME'))) {
            $merged['username'] = env('DB_USERNAME');
        }
        if (empty($merged['password']) && !empty(env('DB_PASSWORD'))) {
            $merged['password'] = env('DB_PASSWORD');
        }

        $merged['driver'] = 'tarantool';

        config()->set('database.connections.tarantool', $merged);
        config()->set('tarantool', $merged);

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