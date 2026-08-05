<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Entities\Task;
use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * Regression tests for the navigation-link bugs reported against the live
 * Geonovum testbed server (github discussion #10):
 *   - Observations(id)/Datastream  → 405 (to-one nav had no route)
 *   - TaskingCapabilities(id)/Thing → 405 (to-one nav had no route)
 *   - POST Things(id)/Locations     → 405 (nested collection was GET-only)
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE observations, features_of_interest, datastreams, tasks, tasking_capabilities, historical_location_locations, historical_locations, thing_locations, locations, things, sensors, observed_properties RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
    config()->set('sensorthings.mqtt.publish.host');
});

/**
 * @return array{0: int, 1: int} [observationId, datastreamId]
 */
function anObservationOnADatastream(): array
{
    $thing = ThingFactory::create(['type' => 'device']);
    $sensor = SensorFactory::create();
    $op = ObservedPropertyFactory::create();
    $datastream = DatastreamFactory::create([
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $op->id,
    ]);
    $foi = FeatureOfInterestFactory::create();
    $observation = ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T10:00:00Z',
        'result' => json_encode(1.0),
    ]);

    return [(int) $observation->id, (int) $datastream->id];
}

it('resolves Observations(id)/Datastream to the parent Datastream', function (): void {
    [$observationId, $datastreamId] = anObservationOnADatastream();

    $response = $this->getJson('/v1.1/Observations('.$observationId.')/Datastream');

    $response->assertOk();
    expect(sta($response)->iotId())->toBe($datastreamId);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/Datastreams('.$datastreamId.')');
})->group('integration');

it('returns STA-404 for Observations(id)/Datastream when the Observation is absent', function (): void {
    $response = $this->getJson('/v1.1/Observations(999999)/Datastream');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('resolves TaskingCapabilities(id)/Thing to the owning connector Thing', function (): void {
    $connector = ThingFactory::create(['type' => 'connector', 'name' => 'Conn']);
    $capability = TaskingCapability::query()->create([
        'name' => 'Set interval',
        'thing_id' => $connector->id,
        'tasking_parameters' => [],
        'properties' => [],
    ]);

    $response = $this->getJson('/v1.1/TaskingCapabilities('.$capability->id.')/Thing');

    $response->assertOk();
    expect(sta($response)->iotId())->toBe($connector->id);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/Things('.$connector->id.')');
})->group('integration');

it('resolves Tasks(id)/TaskingCapability to the parent capability', function (): void {
    $connector = ThingFactory::create(['type' => 'connector']);
    $capability = TaskingCapability::query()->create([
        'name' => 'Cap',
        'thing_id' => $connector->id,
        'tasking_parameters' => [],
        'properties' => [],
    ]);
    $task = Task::query()->create([
        'tasking_capability_id' => $capability->id,
        'tasking_parameters' => ['interval' => 30],
        'status' => 'created',
        'creation_time' => '2026-05-19T10:00:00Z',
    ]);

    $response = $this->getJson('/v1.1/Tasks('.$task->id.')/TaskingCapability');

    $response->assertOk();
    expect(sta($response)->iotId())->toBe((int) $capability->id);
})->group('integration');

it('creates and links a Location via POST Things(id)/Locations (deep-insert)', function (): void {
    $thing = ThingFactory::create(['type' => 'device']);

    $response = $this->postJson('/v1.1/Things('.$thing->id.')/Locations', [
        'name' => 'Pump pad',
        'description' => 'Created through the Thing nested path',
        'encodingType' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();
    expect($body['name'])->toBe('Pump pad');
    $locationId = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/Locations('.$locationId.')');

    // The Location is linked to the Thing…
    $linked = $this->getJson('/v1.1/Things('.$thing->id.')/Locations');
    $linked->assertOk();
    expect(sta($linked)->iotCount())->toBe(1);
    expect(sta($linked)->value()[0]['@iot.id'])->toBe($locationId);

    // …and the § 8.2.3 trigger recorded a HistoricalLocation for the Thing.
    expect(HistoricalLocation::query()->where('thing_id', $thing->id)->count())->toBe(1);
})->group('integration');

it('returns STA-404 for POST Things(id)/Locations when the Thing is absent', function (): void {
    $response = $this->postJson('/v1.1/Things(999999)/Locations', [
        'name' => 'Orphan',
        'description' => 'no parent',
        'encodingType' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');
