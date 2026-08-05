<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/**
 * Pre-STA-010c this file locked the deferral messages for `$expand`,
 * `$select`, `$orderby`. STA-010b removed the `$expand` lock when expand
 * landed; STA-010c removes the `$select` + `$orderby` locks because both
 * are now wired end-to-end (see `SelectTest.php`, `OrderByTest.php`).
 *
 * Per the STA-010 epic, the OData parser surface is complete after
 * STA-010c. There are no remaining deferred options. This file retains
 * one assertion as an explicit "no more deferrals" lock so a future
 * accidental re-introduction of a deferral path surfaces here.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('accepts $select and returns 200 (STA-010c — no longer deferred)', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$select' => 'name']));

    $response->assertOk();
})->group('integration');

it('accepts $orderby and returns 200 (STA-010c — no longer deferred)', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$orderby' => 'id desc']));

    $response->assertOk();
})->group('integration');
