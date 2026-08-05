<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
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
 * @return array{0: Datastream, 1: Thing, 2: Location|null}
 */
function makeFoiAutoResolveBaseFixture(bool $attachLocation): array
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

    $location = null;
    if ($attachLocation) {
        $location = LocationFactory::create([
            'name' => 'Loc',
            'description' => 'd',
            'encoding_type' => 'application/geo+json',
            'location' => ['type' => 'Point', 'coordinates' => [5.0, 53.0]],
        ]);
        $thing->locations()->attach($location->id);
    }

    return [$datastream, $thing, $location];
}

it('POST without FeatureOfInterest auto-resolves from the Thing current Location', function (): void {
    [$datastream] = makeFoiAutoResolveBaseFixture(attachLocation: true);

    $response = $this->postJson('/v1.1/Observations', [
        'phenomenonTime' => '2026-05-19T12:00:00Z',
        'result' => 10,
        'Datastream' => ['@iot.id' => $datastream->id],
    ]);

    $response->assertStatus(201);
    expect(sta($response)->body()['result'])->toBe(10);

    $id = sta($response)->iotId();
    $observation = Observation::query()->find($id);
    expect($observation)->not->toBeNull();
    expect($observation->feature_of_interest_id)->not->toBeNull();

    $foi = FeatureOfInterest::query()->find($observation->feature_of_interest_id);
    expect($foi)->not->toBeNull();
    expect($foi->name)->toBe('Loc');
})->group('integration');

it('POST without FeatureOfInterest returns STA-409 when Thing has no Locations', function (): void {
    [$datastream] = makeFoiAutoResolveBaseFixture(attachLocation: false);

    $response = $this->postJson('/v1.1/Observations', [
        'phenomenonTime' => '2026-05-19T12:00:00Z',
        'result' => 10,
        'Datastream' => ['@iot.id' => $datastream->id],
    ]);

    $response->assertStatus(409);
    expect(sta($response)->errorCode())->toBe('STA-409');
    expect(sta($response)->errorTarget())->toBe('FeatureOfInterest');
})->group('integration');

it('POST with explicit FeatureOfInterest uses the provided FoI even when Thing has a Location', function (): void {
    [$datastream] = makeFoiAutoResolveBaseFixture(attachLocation: true);
    $explicitFoi = FeatureOfInterestFactory::create([
        'name' => 'ExplicitFoI',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [1.0, 2.0]],
    ]);

    $response = $this->postJson('/v1.1/Observations', [
        'phenomenonTime' => '2026-05-19T12:00:00Z',
        'result' => 10,
        'Datastream' => ['@iot.id' => $datastream->id],
        'FeatureOfInterest' => ['@iot.id' => $explicitFoi->id],
    ]);

    $response->assertStatus(201);

    $id = sta($response)->iotId();
    $observation = Observation::query()->find($id);
    expect($observation->feature_of_interest_id)->toBe((int) $explicitFoi->id);
})->group('integration');
