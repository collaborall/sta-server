<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\MissingExtensionException;
use Collaborall\TestbedSensordataServer\Http\Middleware\EnsureExtensionsAvailable;
use Collaborall\TestbedSensordataServer\Support\AssertsExtensions;

// Regression coverage for RULES.md R3.2 — the SensorThings service provider
// must surface MissingExtensionException through the OGC error envelope on
// the first inbound request. Earlier revisions wrapped the assert() call in
// an empty catch(Throwable), which silently swallowed the failure and let
// routes register as if the database were healthy. This file asserts that
// the fail-fast path is wired end-to-end through the
// EnsureExtensionsAvailable middleware.

beforeEach(function (): void {
    // Reset the middleware's cached verification flag so each test exercises
    // the first-request path. Production code never needs to reset.
    EnsureExtensionsAvailable::reset();
});

it('returns the STA-503-EXT envelope when required extensions are missing', function (): void {
    // Bind a stub that always reports the spec-required extensions as missing.
    // This isolates the test from pdo_pgsql availability — the real
    // ExtensionGuard is exercised by ExtensionGuardTest under the integration
    // group, which skips when pdo_pgsql is absent.
    $this->app->bind(AssertsExtensions::class, fn (): AssertsExtensions => new class implements AssertsExtensions
    {
        public function assert(): void
        {
            throw MissingExtensionException::forConnection(
                'pgsql_sta',
                ['timescaledb', 'postgis'],
            );
        }
    });

    $response = $this->getJson('/v1.1/');

    $response->assertStatus(503);

    $sta = sta($response);
    $body = $sta->body();

    expect($body)->toHaveKey('error');
    expect($sta->errorCode())->toBe('STA-503-EXT');
    expect($sta->errorTarget())->toBe('pgsql_sta');
    expect($sta->errorMessage())->toContain('timescaledb');
    expect($sta->errorMessage())->toContain('postgis');
    expect($sta->errorMessage())->toContain('CREATE EXTENSION');
});

it('caches the verification result so the guard runs at most once per process', function (): void {
    $tracker = new class implements AssertsExtensions
    {
        public int $calls = 0;

        public function assert(): void
        {
            $this->calls++;
        }
    };

    $this->app->instance(AssertsExtensions::class, $tracker);

    $this->getJson('/v1.1/')->assertOk();
    $this->getJson('/v1.1/')->assertOk();

    expect($tracker->calls)->toBe(1);
});
