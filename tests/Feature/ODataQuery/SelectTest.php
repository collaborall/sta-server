<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/**
 * `$select` end-to-end against the real Things table on `pgsql_sta`.
 *
 * Things is the witness entity per the STA-010 epic — every other entity
 * uses the same trait and projector, so a green run here implies the
 * pipeline works for the rest. Spec reference: OGC 15-078r6 § 9.4.4.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');

    ThingFactory::create(['name' => 'Pump 1', 'description' => 'Bilge A']);
    ThingFactory::create(['name' => 'Pump 2', 'description' => 'Bilge B']);
});

it('keeps only the selected scalar properties plus the mandatory bookkeeping', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$select' => 'name']));

    $response->assertOk();
    $first = sta($response)->value()[0];

    // Mandatory bookkeeping always emits.
    expect($first)->toHaveKey('@iot.id');
    expect($first)->toHaveKey('@iot.selfLink');
    // Selected scalar emits.
    expect($first)->toHaveKey('name');
    // Unselected scalars are dropped.
    expect($first)->not->toHaveKey('description');
    expect($first)->not->toHaveKey('properties');
    // Unselected navigation links are dropped (client opted out by not naming them).
    expect($first)->not->toHaveKey('Datastreams@iot.navigationLink');
    expect($first)->not->toHaveKey('Locations@iot.navigationLink');
})->group('integration');

it('keeps multiple selected properties', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$select' => 'name,description']));

    $response->assertOk();
    $first = sta($response)->value()[0];

    expect($first)->toHaveKey('name');
    expect($first)->toHaveKey('description');
    expect($first)->not->toHaveKey('properties');
})->group('integration');

it('accepts the @iot.id / @iot.selfLink control-information annotations', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$select' => '@iot.id,name']));

    $response->assertOk();
    $first = sta($response)->value()[0];

    // The annotation is a valid select target — the bookkeeping always emits,
    // and no "unknown property" STA-400 is raised (OGC § 9.2.1).
    expect($first)->toHaveKey('@iot.id');
    expect($first)->toHaveKey('@iot.selfLink');
    expect($first)->toHaveKey('name');
    expect($first)->not->toHaveKey('description');
})->group('integration');

it('returns STA-400 with target $select for an unknown property', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$select' => 'foo']));

    $response->assertStatus(400);
    $sta = sta($response);
    expect($sta->errorCode())->toBe('STA-400');
    expect($sta->errorTarget())->toBe('$select');
    expect($sta->errorMessage())->toContain("'foo'");
})->group('integration');

it('returns STA-400 with target $select for a nested $select path', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$select' => 'Datastreams/name']));

    $response->assertStatus(400);
    expect(sta($response)->errorTarget())->toBe('$select');
    expect(sta($response)->errorMessage())->toContain('nested $select');
})->group('integration');

it('combines $select with $expand — OGC § 9.4.4 inclusion implies expansion', function (): void {
    // Per OGC § 9.4.4, `$expand` implies inclusion. So `$select=name` plus
    // `$expand=Datastreams` should emit `name` AND the inlined Datastreams
    // collection envelope, even though `Datastreams` was not named in
    // `$select`.
    $response = $this->getJson('/v1.1/Things?'.http_build_query([
        '$select' => 'name',
        '$expand' => 'Datastreams',
    ]));

    $response->assertOk();
    $first = sta($response)->value()[0];

    expect($first)->toHaveKey('name');
    expect($first)->toHaveKey('Datastreams'); // inlined per $expand
    expect($first)->not->toHaveKey('description');
})->group('integration');

it('carries $select into @iot.nextLink', function (): void {
    // Seed enough rows to require pagination.
    ThingFactory::create(['name' => 'Pump 3', 'description' => 'Bilge C']);
    ThingFactory::create(['name' => 'Pump 4', 'description' => 'Bilge D']);

    $response = $this->getJson('/v1.1/Things?'.http_build_query([
        '$select' => 'name',
        '$top' => 2,
    ]));

    $response->assertOk();
    $body = sta($response)->body();
    expect($body)->toHaveKey('@iot.nextLink');
    expect(sta($response)->iotNextLink())->toContain('$select=name');
})->group('integration');
