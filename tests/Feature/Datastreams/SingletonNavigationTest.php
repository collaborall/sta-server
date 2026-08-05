<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * OGC 15-078r6 § 8.2.4 — the singleton navigations OUT of a Datastream
 * (Thing / Sensor / ObservedProperty). The DatastreamResource advertises
 * these navigation links, so each must resolve to the related entity rather
 * than the 405 a missing route produced.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE datastreams, sensors, observed_properties, things RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/**
 * @return array{0: int, 1: int, 2: int, 3: int} [datastreamId, thingId, sensorId, observedPropertyId]
 */
function linkedDatastream(): array
{
    $thing = ThingFactory::create(['type' => 'device']);
    $sensor = SensorFactory::create();
    $observedProperty = ObservedPropertyFactory::create();
    $datastream = DatastreamFactory::create([
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $observedProperty->id,
    ]);

    return [$datastream->id, $thing->id, $sensor->id, $observedProperty->id];
}

it('resolves Datastreams({id})/ObservedProperty to the related entity', function (): void {
    [$datastreamId, , , $observedPropertyId] = linkedDatastream();

    $response = $this->getJson('/v1.1/Datastreams('.$datastreamId.')/ObservedProperty');

    $response->assertOk();
    expect(sta($response)->iotId())->toBe($observedPropertyId);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/ObservedProperties('.$observedPropertyId.')');
})->group('integration');

it('resolves Datastreams({id})/Sensor to the related entity', function (): void {
    [$datastreamId, , $sensorId] = linkedDatastream();

    $response = $this->getJson('/v1.1/Datastreams('.$datastreamId.')/Sensor');

    $response->assertOk();
    expect(sta($response)->iotId())->toBe($sensorId);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/Sensors('.$sensorId.')');
})->group('integration');

it('resolves Datastreams({id})/Thing to the related entity', function (): void {
    [$datastreamId, $thingId] = linkedDatastream();

    $response = $this->getJson('/v1.1/Datastreams('.$datastreamId.')/Thing');

    $response->assertOk();
    expect(sta($response)->iotId())->toBe($thingId);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/Things('.$thingId.')');
})->group('integration');

it('returns STA-404 when the parent Datastream does not exist', function (): void {
    $response = $this->getJson('/v1.1/Datastreams(999999)/ObservedProperty');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');
