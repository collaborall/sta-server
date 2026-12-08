<?php

declare(strict_types=1);
use App\Modules\SensorThings\Http\Middleware\StaGate;

/*
| Host-side overrides for the package's default config/sensorthings.php.
|
| Applied with Config::set in SensorThingsServiceProvider::register(), NOT
| with mergeConfigFrom: the image publishes the package config to
| config/sensorthings.php, and mergeConfigFrom lets that published file win.
| That is how `middleware` stayed `[]` on the live server and every write
| went through without a token (7-12-2026).
|
| Keep this file short: only keys whose package default does not fit.
*/
return [
    'auth_middleware' => env('STA_AUTH_MIDDLEWARE', 'auth:sanctum'),

    // StaGate resolves the Sanctum guard itself; no `auth:sanctum` here, or
    // anonymous public reads would be rejected too.
    'middleware' => [
        StaGate::class,
    ],

    // Reads stay public (Sensor Portal, demos). Writes always need a token
    // with the `sta.write` ability.
    'public_reads' => filter_var(env('STA_PUBLIC_READS', true), FILTER_VALIDATE_BOOLEAN),

    'gates' => [
        'read' => 'sta.read',
        'write' => 'sta.write',
        'secrets_write' => 'secrets.write',
    ],

    'links' => [
        'base_url' => env('STA_BASE_URL'),
    ],
];
