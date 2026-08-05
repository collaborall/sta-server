<?php

declare(strict_types=1);

namespace App\Modules\SensorThings;

use App\Modules\SensorThings\Policies\SensorThingsAccessPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Host-side wiring for the collaborall/testbed-sensordata-server package.
 *
 * Thin by design: this provider only defines the Gate abilities and merges
 * a thin host config override. The package itself registers its own routes
 * under `/v1.1` and applies host-supplied middleware from
 * `config('sensorthings.middleware')` — so we must NOT wrap or re-load the
 * package route file here (see STA-016 reviewer #9; double evaluation
 * leaked every STA route at the host application root).
 */
final class SensorThingsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(
            __DIR__ . '/Config/sensorthings.php',
            'sensorthings',
        );
    }

    public function boot(): void
    {
        $this->registerGates();
    }

    private function registerGates(): void
    {
        $abilities = (array) config('sensorthings.gates', [
            'read' => 'sta.read',
            'write' => 'sta.write',
        ]);

        Gate::define((string) ($abilities['read'] ?? 'sta.read'), [SensorThingsAccessPolicy::class, 'read']);
        Gate::define((string) ($abilities['write'] ?? 'sta.write'), [SensorThingsAccessPolicy::class, 'write']);
    }
}
