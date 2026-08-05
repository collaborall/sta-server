<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\MissingExtensionException;
use Collaborall\TestbedSensordataServer\Support\ExtensionGuard;
use Illuminate\Support\Facades\DB;

// Integration tests in this file talk to real Postgres. They require the
// pdo_pgsql PHP extension to be loaded. If it isn't (sandboxed dev workstation
// without root, for example), skip cleanly so the suite still tells you about
// the rest. CI installs pdo_pgsql explicitly, so these are exercised there.
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }
});

it('passes when timescaledb and postgis are present on pgsql_sta', function (): void {
    /** @var ExtensionGuard $guard */
    $guard = $this->app->make(ExtensionGuard::class);

    // The contract is "no exception is thrown"; assert via the non-throwing
    // behaviour wrapper so the suite does not flag this as risky under
    // beStrictAboutTestsThatDoNotTestAnything.
    expect(static fn () => $guard->assert())->not->toThrow(MissingExtensionException::class);
})->group('integration');

it('reports every missing extension in the error message', function (): void {
    config()->set('sensorthings.extensions_required', ['timescaledb', 'postgis', 'this_does_not_exist']);

    /** @var ExtensionGuard $guard */
    $guard = $this->app->make(ExtensionGuard::class);

    expect(static fn () => $guard->assert())
        ->toThrow(MissingExtensionException::class, 'this_does_not_exist');
})->group('integration');

it('raises a clear error when the connection is unreachable', function (): void {
    config()->set('database.connections.pgsql_sta_broken', [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 1,
        'database' => 'no-such-db',
        'username' => 'no',
        'password' => 'no',
    ]);
    config()->set('sensorthings.connection', 'pgsql_sta_broken');

    /** @var ExtensionGuard $guard */
    $guard = app(ExtensionGuard::class);

    expect(static fn () => $guard->assert())
        ->toThrow(MissingExtensionException::class, 'pgsql_sta_broken');
})->group('integration');

it('round-trips the verify-extensions migration on pgsql_sta', function (): void {
    $exit = (int) $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    $exit = (int) $this->artisan('migrate:rollback', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    $exit = (int) $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    /** @var array<int, object{extname: string}> $rows */
    $rows = DB::connection('pgsql_sta')->select(
        'SELECT extname FROM pg_extension WHERE extname IN (?, ?)',
        ['timescaledb', 'postgis'],
    );

    expect(count($rows))->toBe(2);
})->group('integration');
