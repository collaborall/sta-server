<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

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

function makeInverseFoiFixture(): Observation
{
    $thing = ThingFactory::create(['name' => 'T']);
    $sensor = SensorFactory::create([
        'name' => 'S',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'm',
    ]);
    $op = ObservedPropertyFactory::create([
        'name' => 'OP',
        'definition' => 'https://example.org/op',
        'description' => 'd',
    ]);
    $datastream = DatastreamFactory::create([
        'name' => 'DS',
        'description' => 'd',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $op->id,
    ]);
    $foi = FeatureOfInterestFactory::create([
        'name' => 'PinnedFoI',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    return ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T10:00:00Z',
        'result' => json_encode(1.0),
    ]);
}

it('GET /Observations(id)/FeatureOfInterest returns the single associated FoI', function (): void {
    $observation = makeInverseFoiFixture();
    $id = (int) $observation->id;

    $response = $this->getJson('/v1.1/Observations('.$id.')/FeatureOfInterest');

    $response->assertOk();
    $body = sta($response)->body();
    // Single-entity envelope — not a collection.
    expect($body)->not->toHaveKey('@iot.count');
    expect($body)->not->toHaveKey('value');
    expect($body['name'])->toBe('PinnedFoI');
    expect($body)->toHaveKey('@iot.id');
    expect($body)->toHaveKey('@iot.selfLink');
})->group('integration');

it('GET /Observations(id)/FeatureOfInterest returns STA-404 when Observation does not exist', function (): void {
    $response = $this->getJson('/v1.1/Observations(999999)/FeatureOfInterest');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Observations(999999)');
})->group('integration');
