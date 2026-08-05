<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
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

/**
 * @return array{0: Observation, 1: Datastream, 2: FeatureOfInterest}
 */
function makeDestroyObservationFixture(): array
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
    $observation = ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T10:00:00Z',
        'result' => json_encode(1.0),
    ]);

    return [$observation, $datastream, $foi];
}

it('DELETE removes the entity and echoes @iot.id', function (): void {
    [$observation] = makeDestroyObservationFixture();
    $id = (int) $observation->id;

    $response = $this->deleteJson('/v1.1/Observations('.$id.')');

    $response->assertOk();
    expect(sta($response)->body())->toBe(['@iot.id' => $id]);
    expect(Observation::query()->find($id))->toBeNull();
})->group('integration');

it('DELETE on a missing entity returns STA-404', function (): void {
    $response = $this->deleteJson('/v1.1/Observations(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Observations(999999)');
})->group('integration');

it('returns STA-409 when deleting a Datastream that has dependent Observations', function (): void {
    [, $datastream] = makeDestroyObservationFixture();

    $response = $this->deleteJson('/v1.1/Datastreams('.$datastream->id.')');

    $response->assertStatus(409);
    expect(sta($response)->errorCode())->toBe('STA-409');
    expect(sta($response)->errorTarget())->toBe('Datastreams('.$datastream->id.')');
})->group('integration');

it('returns STA-409 when deleting a FeatureOfInterest that has dependent Observations', function (): void {
    [, , $foi] = makeDestroyObservationFixture();

    $response = $this->deleteJson('/v1.1/FeaturesOfInterest('.$foi->id.')');

    $response->assertStatus(409);
    expect(sta($response)->errorCode())->toBe('STA-409');
    expect(sta($response)->errorTarget())->toBe('FeaturesOfInterest('.$foi->id.')');
})->group('integration');

it('allows deleting Datastream and FoI after Observations are removed', function (): void {
    [$observation, $datastream, $foi] = makeDestroyObservationFixture();

    $this->deleteJson('/v1.1/Observations('.$observation->id.')')->assertOk();
    $this->deleteJson('/v1.1/Datastreams('.$datastream->id.')')->assertOk();
    $this->deleteJson('/v1.1/FeaturesOfInterest('.$foi->id.')')->assertOk();
})->group('integration');
