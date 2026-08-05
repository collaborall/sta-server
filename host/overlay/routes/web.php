<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
| Host landing page. Replaces Laravel's default welcome.blade.php with a
| lightweight, branded front page describing the OGC SensorThings server.
| Purely informational — no DB access, so it stays fast and unauthenticated.
| All API surface lives under the package's /v1.1 prefix (routes/sta.php).
*/
Route::get('/', static function () {
    $prefix = trim((string) config('sensorthings.route_prefix', 'v1.1'), '/');

    return view('welcome', [
        'prefix' => $prefix,
        'baseUrl' => rtrim((string) (config('sensorthings.links.base_url') ?: url('/'.$prefix)), '/'),
    ]);
})->name('home');
