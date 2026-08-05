<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;
use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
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
        'TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, locations, things, sensors, observed_properties RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/**
 * @return array{0: Datastream, 1: Thing, 2: Sensor, 3: ObservedProperty}
 */
function makeDestroyFixture(): array
{
    $thing = ThingFactory::create(['name' => 'T']);
    $sensor = SensorFactory::create([
        'name' => 'S',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'm',
    ]);
    $observedProperty = ObservedPropertyFactory::create([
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
        'observed_property_id' => $observedProperty->id,
    ]);

    return [$datastream, $thing, $sensor, $observedProperty];
}

it('DELETE removes the entity and echoes @iot.id', function (): void {
    [$datastream] = makeDestroyFixture();
    $id = (int) $datastream->id;

    $response = $this->deleteJson('/v1.1/Datastreams('.$id.')');

    $response->assertOk();
    expect(sta($response)->body())->toBe(['@iot.id' => $id]);
    expect(Datastream::query()->find($id))->toBeNull();
})->group('integration');

it('DELETE on a missing entity returns STA-404', function (): void {
    $response = $this->deleteJson('/v1.1/Datastreams(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Datastreams(999999)');
})->group('integration');

it('returns STA-409 when deleting a Thing that has dependent Datastreams', function (): void {
    [, $thing] = makeDestroyFixture();

    $response = $this->deleteJson('/v1.1/Things('.$thing->id.')');

    $response->assertStatus(409);
    expect(sta($response)->errorCode())->toBe('STA-409');
    expect(sta($response)->errorTarget())->toBe('Things('.$thing->id.')');
})->group('integration');

it('returns STA-409 when deleting a Sensor that has dependent Datastreams', function (): void {
    [, , $sensor] = makeDestroyFixture();

    $response = $this->deleteJson('/v1.1/Sensors('.$sensor->id.')');

    $response->assertStatus(409);
    expect(sta($response)->errorCode())->toBe('STA-409');
    expect(sta($response)->errorTarget())->toBe('Sensors('.$sensor->id.')');
})->group('integration');

it('returns STA-409 when deleting an ObservedProperty that has dependent Datastreams', function (): void {
    [, , , $observedProperty] = makeDestroyFixture();

    $response = $this->deleteJson('/v1.1/ObservedProperties('.$observedProperty->id.')');

    $response->assertStatus(409);
    expect(sta($response)->errorCode())->toBe('STA-409');
    expect(sta($response)->errorTarget())->toBe('ObservedProperties('.$observedProperty->id.')');
})->group('integration');

it('allows deleting a Thing once its Datastreams are removed', function (): void {
    [$datastream, $thing] = makeDestroyFixture();
    $this->deleteJson('/v1.1/Datastreams('.$datastream->id.')')->assertOk();

    $response = $this->deleteJson('/v1.1/Things('.$thing->id.')');

    $response->assertOk();
    expect(sta($response)->body())->toBe(['@iot.id' => (int) $thing->id]);
})->group('integration');
