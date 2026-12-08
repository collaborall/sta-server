<?php

declare(strict_types=1);

namespace App\Modules\SensorThings;

use App\Modules\SensorThings\Policies\SensorThingsAccessPolicy;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Host wiring for the collaborall/testbed-sensordata-server package.
 *
 * Three jobs:
 * 1. Inject the `pgsql_sta` connection into Laravel's database config so we
 *    don't need to overlay the full vendor config/database.php.
 * 2. Force the host overrides onto `sensorthings.*` (see applyHostConfig).
 * 3. Register the `sta.read` and `sta.write` gates.
 */
final class SensorThingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->registerDatabaseConnection();

        $this->applyHostConfig();
    }

    public function boot(): void
    {
        $this->registerGates();
    }

    private function registerDatabaseConnection(): void
    {
        Config::set('database.connections.pgsql_sta', [
            'driver' => 'pgsql',
            'host' => env('STA_DB_HOST', '127.0.0.1'),
            'port' => env('STA_DB_PORT', '5432'),
            'database' => env('STA_DB_DATABASE', 'sensorthings'),
            'username' => env('STA_DB_USERNAME', 'sta'),
            'password' => env('STA_DB_PASSWORD', ''),
            'charset' => 'utf8',
            'prefix' => '',
            'prefix_indexes' => true,
            'search_path' => env('STA_DB_SCHEMA', 'public'),
            'sslmode' => env('STA_DB_SSLMODE', 'prefer'),
        ]);
    }

    /**
     * Set each host override key explicitly. mergeConfigFrom would let the
     * published config/sensorthings.php (written by `vendor:publish` in the
     * image build) win, which left `middleware` empty and the write gate off.
     */
    private function applyHostConfig(): void
    {
        /** @var array<string, mixed> $overrides */
        $overrides = require __DIR__.'/Config/sensorthings.php';

        foreach ($overrides as $key => $value) {
            Config::set("sensorthings.{$key}", $value);
        }
    }

    private function registerGates(): void
    {
        $abilities = (array) config('sensorthings.gates', [
            'read' => 'sta.read',
            'write' => 'sta.write',
            'secrets_write' => 'secrets.write',
        ]);

        Gate::define((string) ($abilities['read'] ?? 'sta.read'), [SensorThingsAccessPolicy::class, 'read']);
        Gate::define((string) ($abilities['write'] ?? 'sta.write'), [SensorThingsAccessPolicy::class, 'write']);
        Gate::define((string) ($abilities['secrets_write'] ?? 'secrets.write'), [SensorThingsAccessPolicy::class, 'secretsWrite']);
    }
}
