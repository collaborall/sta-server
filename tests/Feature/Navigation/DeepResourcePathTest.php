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
 * OGC 15-078r6 § 9.2.4 / § 9.3.2 — arbitrary-depth navigation chaining, the
 * remaining part of the reported bug thread:
 *   - Observations(1)/Datastream/Thing
 *   - Observations(1)/Datastream/Thing/Locations
 * Resolved generically by ResourcePathController walking NavigationMap.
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

/**
 * @return array{observationId: int, datastreamId: int, thingId: int, locationId: int, sensorId: int, foiId: int}
 */
function seedChain(): array
{
    $thing = ThingFactory::create(['name' => 'T', 'type' => 'device']);
    $location = LocationFactory::create(['name' => 'L']);
    $thing->locations()->attach($location->id);

    $sensor = SensorFactory::create(['name' => 'S']);
    $op = ObservedPropertyFactory::create(['name' => 'OP']);
    $datastream = DatastreamFactory::create([
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $op->id,
    ]);
    $foi = FeatureOfInterestFactory::create(['name' => 'FoI']);
    $observation = ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T10:00:00Z',
        'result' => json_encode(1.0),
    ]);

    return [
        'observationId' => (int) $observation->id,
        'datastreamId' => (int) $datastream->id,
        'thingId' => (int) $thing->id,
        'locationId' => (int) $location->id,
        'sensorId' => (int) $sensor->id,
        'foiId' => (int) $foi->id,
    ];
}

it('resolves a 2-hop path Observations(id)/Datastream/Thing to the singleton', function (): void {
    $ids = seedChain();

    $response = $this->getJson('/v1.1/Observations('.$ids['observationId'].')/Datastream/Thing');

    $response->assertOk();
    expect(sta($response)->iotId())->toBe($ids['thingId']);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/Things('.$ids['thingId'].')');
})->group('integration');

it('resolves a 3-hop path Observations(id)/Datastream/Thing/Locations to the collection', function (): void {
    $ids = seedChain();

    $response = $this->getJson('/v1.1/Observations('.$ids['observationId'].')/Datastream/Thing/Locations');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['@iot.id'])->toBe($ids['locationId']);
})->group('integration');

it('resolves a keyed intermediate collection Things(id)/Datastreams(id)/Observations', function (): void {
    $ids = seedChain();

    $response = $this->getJson(
        '/v1.1/Things('.$ids['thingId'].')/Datastreams('.$ids['datastreamId'].')/Observations'
    );

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['@iot.id'])->toBe($ids['observationId']);
})->group('integration');

it('honours $top/$skip/$count on a deep terminal collection', function (): void {
    $ids = seedChain();
    // Add a second observation so paging is observable.
    ObservationFactory::create([
        'datastream_id' => $ids['datastreamId'],
        'feature_of_interest_id' => $ids['foiId'],
        'phenomenon_time' => '2026-05-19T11:00:00Z',
        'result' => json_encode(2.0),
    ]);

    $response = $this->getJson('/v1.1/Things('.$ids['thingId'].')/Datastreams('.$ids['datastreamId'].')/Observations?$top=1');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(2);
    expect(sta($response)->value())->toHaveCount(1);
    expect(sta($response)->iotNextLink())->toContain('Datastreams('.$ids['datastreamId'].')/Observations');
})->group('integration');

it('returns STA-404 when an intermediate entity in the chain is absent', function (): void {
    $response = $this->getJson('/v1.1/Observations(999999)/Datastream/Thing');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('returns STA-400 for an unknown navigation property mid-chain', function (): void {
    $ids = seedChain();

    $response = $this->getJson('/v1.1/Observations('.$ids['observationId'].')/Datastream/Bogus');

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
})->group('integration');

it('returns STA-400 when a single-valued navigation carries a key', function (): void {
    $ids = seedChain();

    $response = $this->getJson('/v1.1/Observations('.$ids['observationId'].')/Datastream/Thing(1)');

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
})->group('integration');

it('does not shadow the existing single-hop navigation routes', function (): void {
    $ids = seedChain();

    // Single hop still served by the dedicated route (behaviour unchanged).
    $response = $this->getJson('/v1.1/Observations('.$ids['observationId'].')/Datastream');
    $response->assertOk();
    expect(sta($response)->iotId())->toBe($ids['datastreamId']);
})->group('integration');
