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

function makeObservationUpdateFixture(): Observation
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
        'name' => 'F',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    return ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T10:00:00Z',
        'result' => json_encode(10.0),
    ]);
}

it('PATCH updates the result value', function (): void {
    $observation = makeObservationUpdateFixture();
    $id = (int) $observation->id;

    $response = $this->patchJson('/v1.1/Observations('.$id.')', ['result' => 99.9]);

    $response->assertOk();
    expect(sta($response)->body()['result'])->toBe(99.9);
})->group('integration');

it('PATCH with empty body is a no-op (200)', function (): void {
    $observation = makeObservationUpdateFixture();
    $id = (int) $observation->id;

    $response = $this->patchJson('/v1.1/Observations('.$id.')', []);

    $response->assertOk();
    expect(sta($response)->iotId())->toBe($id);
})->group('integration');

it('PATCH with malformed phenomenonTime returns STA-422', function (): void {
    $observation = makeObservationUpdateFixture();
    $id = (int) $observation->id;

    $response = $this->patchJson('/v1.1/Observations('.$id.')', ['phenomenonTime' => 'not-a-date']);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('phenomenonTime');
})->group('integration');

it('PUT replaces the entity', function (): void {
    $observation = makeObservationUpdateFixture();
    $id = (int) $observation->id;
    $datastreamId = (int) $observation->datastream_id;
    $foiId = (int) $observation->feature_of_interest_id;

    $response = $this->putJson('/v1.1/Observations('.$id.')', [
        'phenomenonTime' => '2026-05-19T15:00:00Z',
        'result' => 'replaced',
        'Datastream' => ['@iot.id' => $datastreamId],
        'FeatureOfInterest' => ['@iot.id' => $foiId],
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['result'])->toBe('replaced');
    expect($body['phenomenonTime'])->toContain('2026-05-19T15:00:00');
    expect($body['resultQuality'])->toBeNull();
    expect($body['parameters'])->toBeNull();
})->group('integration');
