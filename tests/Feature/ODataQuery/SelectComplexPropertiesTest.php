<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * `$select` must accept complex / JSON / geometry / temporal properties the
 * Resource emits (e.g. `properties`, `location`, `unitOfMeasurement`,
 * `result`), not only the `$filter`-able scalar columns. The live testbed
 * server rejected `$select=...,properties` with
 *   STA-400 "unknown property 'properties'"
 * because the projector validated against the narrower filter allowlist.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE observations, features_of_interest, datastreams, historical_location_locations, historical_locations, thing_locations, locations, things, sensors, observed_properties RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('accepts the exact reported query: $select=id,name,description,properties + $expand=Locations', function (): void {
    $thing = ThingFactory::create([
        'name' => 'Pump 1',
        'description' => 'Bilge A',
        'properties' => ['manufacturer' => 'ACME', 'serial' => 'X-1'],
    ]);
    $location = LocationFactory::create(['name' => 'Pad A']);
    $thing->locations()->attach($location->id);

    $response = $this->getJson(
        '/v1.1/Things?'.http_build_query([
            '$select' => 'id,name,description,properties',
            '$top' => 1000,
            '$expand' => 'Locations',
        ])
    );

    $response->assertOk();
    $first = sta($response)->value()[0];

    expect($first)->toHaveKey('@iot.id');
    expect($first)->toHaveKey('name');
    expect($first)->toHaveKey('description');
    // The property that used to STA-400.
    expect($first)->toHaveKey('properties');
    expect($first['properties'])->toEqual(['manufacturer' => 'ACME', 'serial' => 'X-1']);
    // $expand implies inclusion — Locations comes back inlined, not stripped.
    expect($first)->toHaveKey('Locations');
    $locations = $first['Locations'];
    expect($locations)->toBeArray();
    /** @var list<array<string, mixed>> $locations */
    expect($locations[0]['name'])->toBe('Pad A');
    // A property not named in $select is still dropped.
    expect($first)->not->toHaveKey('type');
})->group('integration');

it('selects a geometry property (Locations/location)', function (): void {
    LocationFactory::create(['name' => 'Pad A']);

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$select' => 'name,location']));

    $response->assertOk();
    $first = sta($response)->value()[0];
    expect($first)->toHaveKey('name');
    expect($first)->toHaveKey('location');
    expect($first)->not->toHaveKey('properties');
})->group('integration');

it('selects complex Observation properties (result, parameters)', function (): void {
    $thing = ThingFactory::create();
    $datastream = DatastreamFactory::create([
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => SensorFactory::create()->id,
        'observed_property_id' => ObservedPropertyFactory::create()->id,
    ]);
    ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => FeatureOfInterestFactory::create()->id,
        'phenomenon_time' => '2026-05-19T10:00:00Z',
        'result' => json_encode(42.0),
    ]);

    $response = $this->getJson('/v1.1/Observations?'.http_build_query(['$select' => 'result,phenomenonTime']));

    $response->assertOk();
    $first = sta($response)->value()[0];
    expect($first)->toHaveKey('result');
    expect($first)->toHaveKey('phenomenonTime');
})->group('integration');

it('still rejects a genuinely unknown property with STA-400', function (): void {
    ThingFactory::create();

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$select' => 'nope']));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$select');
})->group('integration');
