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
function makeShowFixture(): array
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
        'name' => 'AirTemp',
        'description' => 'Outdoor air temperature',
        'unit_of_measurement' => ['name' => 'Celsius', 'symbol' => '°C', 'definition' => 'https://example.org/celsius'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $observedProperty->id,
        'properties' => ['siteId' => 42],
    ]);

    return [$datastream, $thing, $sensor, $observedProperty];
}

it('returns a single Datastream in the OGC entity envelope', function (): void {
    [$datastream] = makeShowFixture();

    $response = $this->getJson('/v1.1/Datastreams('.$datastream->id.')');

    $response->assertOk();
    $body = sta($response)->body();

    $id = (int) $datastream->id;
    expect(sta($response)->iotId())->toBe($id);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/Datastreams('.$id.')');
    expect($body['name'])->toBe('AirTemp');
    expect($body['description'])->toBe('Outdoor air temperature');
    expect($body['unitOfMeasurement'])->toBe(['name' => 'Celsius', 'symbol' => '°C', 'definition' => 'https://example.org/celsius']);
    expect($body['observationType'])->toBe(ObservationTypes::MEASUREMENT);
    expect($body['phenomenonTime'])->toBeNull();
    expect($body['resultTime'])->toBeNull();
    expect($body['observedArea'])->toBeNull();
    expect($body['properties'])->toBe(['siteId' => 42]);
    expect($body['Thing@iot.navigationLink'])->toBe('http://localhost/v1.1/Datastreams('.$id.')/Thing');
    expect($body['Sensor@iot.navigationLink'])->toBe('http://localhost/v1.1/Datastreams('.$id.')/Sensor');
    expect($body['ObservedProperty@iot.navigationLink'])->toBe('http://localhost/v1.1/Datastreams('.$id.')/ObservedProperty');
    expect($body['Observations@iot.navigationLink'])->toBe('http://localhost/v1.1/Datastreams('.$id.')/Observations');
})->group('integration');

it('exposes an Observations link whose target resolves to the nested collection (STA-008+)', function (): void {
    [$datastream] = makeShowFixture();

    $body = sta($this->getJson('/v1.1/Datastreams('.$datastream->id.')'))->body();

    expect($body['Observations@iot.navigationLink'])->toBeString();
    expect($body['Observations@iot.navigationLink'])->toContain('/Datastreams('.$datastream->id.')/Observations');

    // STA-008 wired the Observations nested endpoint — the link now resolves
    // to an empty (or populated) collection envelope rather than 404.
    $hit = $this->getJson('/v1.1/Datastreams('.$datastream->id.')/Observations');
    $hit->assertOk();
    $hitBody = sta($hit)->body();
    expect($hitBody['@iot.count'])->toBe(0);
    expect($hitBody['value'])->toBe([]);
})->group('integration');

it('returns STA-404 envelope when the Datastream does not exist', function (): void {
    $response = $this->getJson('/v1.1/Datastreams(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Datastreams(999999)');
})->group('integration');

it('rejects non-numeric ids at the routing layer', function (): void {
    $response = $this->getJson('/v1.1/Datastreams(abc)');

    $response->assertStatus(405);
})->group('integration');
