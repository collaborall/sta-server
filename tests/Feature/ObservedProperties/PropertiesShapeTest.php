<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, observed_properties RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/*
 * OGC 15-078r6 § 8.2.6 defines `properties` as a JSON Map. An empty value
 * must serialise as `{}`, not `[]`. ADR-0006 locks the Map shape for every
 * entity carrying a `properties` field — Thing's regression is covered by
 * `tests/Feature/Things/PropertiesShapeTest.php`, Location's and Sensor's by
 * the matching tests; this file is the equivalent for ObservedProperty. We
 * assert against the raw response body because PHP's json_decode cannot
 * distinguish `{}` from `[]` once both have collapsed to an empty associative
 * array.
 */

it('serialises an unset properties Map as {} when fetched after creation', function (): void {
    $store = $this->postJson('/v1.1/ObservedProperties', [
        'name' => 'EmptyPropsObservedProperty',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
    ]);

    $store->assertStatus(201);
    $id = sta($store)->iotId();

    $show = $this->getJson('/v1.1/ObservedProperties('.$id.')');
    $show->assertOk();

    $raw = $show->getContent();

    expect($raw)->toContain('"properties":{}');
    expect($raw)->not->toContain('"properties":[]');
    expect($raw)->not->toContain('"properties":null');
})->group('integration');

it('serialises an explicit empty properties Map as {} on POST response', function (): void {
    $response = $this->postJson('/v1.1/ObservedProperties', [
        'name' => 'ExplicitEmptyOP',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
        'properties' => [],
    ]);

    $response->assertStatus(201);

    $raw = $response->getContent();

    expect($raw)->toContain('"properties":{}');
    expect($raw)->not->toContain('"properties":[]');
})->group('integration');

it('still serialises a populated properties Map as a JSON object', function (): void {
    $store = $this->postJson('/v1.1/ObservedProperties', [
        'name' => 'PopulatedOP',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
        'properties' => ['site' => 'A'],
    ]);

    $store->assertStatus(201);
    $id = sta($store)->iotId();

    $show = $this->getJson('/v1.1/ObservedProperties('.$id.')');
    $show->assertOk();

    $raw = $show->getContent();

    expect($raw)->toContain('"properties":{"site":"A"}');
})->group('integration');
