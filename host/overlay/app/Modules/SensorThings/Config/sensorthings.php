<?php

declare(strict_types=1);
use App\Modules\SensorThings\Http\Middleware\StaGate;

/*
| Host-side overrides for the package's default config/sensorthings.php.
| Only override keys whose default does not fit this host. Everything else
| inherits — keep this file as short as possible to minimise drift.
*/
return [
    'auth_middleware' => env('STA_AUTH_MIDDLEWARE', 'auth:sanctum'),

    'middleware' => [
        env('STA_AUTH_MIDDLEWARE', 'auth:sanctum'),
        StaGate::class,
    ],

    'gates' => [
        'read' => 'sta.read',
        'write' => 'sta.write',
    ],

    'links' => [
        'base_url' => env('STA_BASE_URL'),
    ],
];
