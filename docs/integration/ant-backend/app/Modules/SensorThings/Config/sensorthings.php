<?php

declare(strict_types=1);

/*
| Host-side overrides for the package's default config/sensorthings.php.
| Only override keys whose default does not fit ant-backend. Everything else
| inherits — keep this file as short as possible to minimise drift.
*/
return [
    'auth_middleware' => env('STA_AUTH_MIDDLEWARE', 'auth:sanctum'),

    /*
    | Host middleware applied to the package's `/v1.1` route group. The
    | package merges this into its own route group declaratively — DO NOT
    | wrap the package route file in a second Route::group() on the host
    | side, that would re-evaluate every route and leak duplicates at the
    | host application root (STA-016).
    */
    'middleware' => [
        env('STA_AUTH_MIDDLEWARE', 'auth:sanctum'),
        \App\Modules\SensorThings\Http\Middleware\StaGate::class,
    ],

    'gates' => [
        'read' => 'sta.read',
        'write' => 'sta.write',
    ],

    'links' => [
        'base_url' => env('STA_BASE_URL'),
    ],
];
