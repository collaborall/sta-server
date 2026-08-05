<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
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
 * @return array{0: int, 1: int, 2: int}
 */
function makeStoreParents(): array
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

    return [
        (int) $thing->id,
        (int) $sensor->id,
        (int) $observedProperty->id,
    ];
}

function validStorePayload(int $thingId, int $sensorId, int $opId): array
{
    return [
        'name' => 'TempStream',
        'description' => 'Outdoor temperature stream',
        'unitOfMeasurement' => [
            'name' => 'degree Celsius',
            'symbol' => '°C',
            'definition' => 'https://qudt.org/vocab/unit/DEG_C',
        ],
        'observationType' => ObservationTypes::MEASUREMENT,
        'properties' => ['vendor' => 'Acme'],
        'Thing' => ['@iot.id' => $thingId],
        'Sensor' => ['@iot.id' => $sensorId],
        'ObservedProperty' => ['@iot.id' => $opId],
    ];
}

it('creates a Datastream and returns 201 with Location header', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();

    $response = $this->postJson('/v1.1/Datastreams', validStorePayload($thingId, $sensorId, $opId));

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['name'])->toBe('TempStream');
    expect($body['description'])->toBe('Outdoor temperature stream');
    expect($body['unitOfMeasurement'])->toBe([
        'name' => 'degree Celsius',
        'symbol' => '°C',
        'definition' => 'https://qudt.org/vocab/unit/DEG_C',
    ]);
    expect($body['observationType'])->toBe(ObservationTypes::MEASUREMENT);
    expect($body['observedArea'])->toBeNull();
    expect($body['properties'])->toBe(['vendor' => 'Acme']);
    expect($body['phenomenonTime'])->toBeNull();
    expect($body['resultTime'])->toBeNull();
    expect($body)->toHaveKey('@iot.id');
    expect($body)->toHaveKey('@iot.selfLink');
    expect($body)->toHaveKey('Thing@iot.navigationLink');
    expect($body)->toHaveKey('Sensor@iot.navigationLink');
    expect($body)->toHaveKey('ObservedProperty@iot.navigationLink');
    expect($body)->toHaveKey('Observations@iot.navigationLink');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/Datastreams('.$id.')');

    expect(Datastream::query()->find($id))->not->toBeNull();
})->group('integration');

it('accepts an observedArea GeoJSON polygon and round-trips it', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();

    $payload = validStorePayload($thingId, $sensorId, $opId);
    $payload['observedArea'] = [
        'type' => 'Polygon',
        'coordinates' => [[
            [4.0, 52.0],
            [4.5, 52.0],
            [4.5, 52.5],
            [4.0, 52.5],
            [4.0, 52.0],
        ]],
    ];

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['observedArea']['type'])->toBe('Polygon');
    expect($body['observedArea']['coordinates'][0][0])->toBe([4.0, 52.0]);
})->group('integration');

it('returns STA-422 envelope when name is missing', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, $opId);
    unset($payload['name']);

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('returns STA-422 envelope when description is missing', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, $opId);
    unset($payload['description']);

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('description');
})->group('integration');

it('returns STA-422 envelope when unitOfMeasurement is missing', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, $opId);
    unset($payload['unitOfMeasurement']);

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('unitOfMeasurement');
})->group('integration');

// OGC 18-088 Table 10 — a unitless Datastream (e.g. OM_TruthObservation)
// SHALL carry null unitOfMeasurement values. A boolean/PIR-style stream with
// an explicit null symbol must be accepted and round-trip the null.
it('accepts a unitOfMeasurement with an explicit null symbol', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, $opId);
    $payload['observationType'] = ObservationTypes::TRUTH_OBSERVATION;
    $payload['unitOfMeasurement'] = [
        'name' => 'idle | active',
        'symbol' => null,
        'definition' => 'boolean, active when motion was detected',
    ];

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(201);
    expect(sta($response)->body()['unitOfMeasurement'])->toBe([
        'name' => 'idle | active',
        'symbol' => null,
        'definition' => 'boolean, active when motion was detected',
    ]);
})->group('integration');

it('accepts a unitOfMeasurement with all three values null', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, $opId);
    $payload['observationType'] = ObservationTypes::TRUTH_OBSERVATION;
    $payload['unitOfMeasurement'] = ['name' => null, 'symbol' => null, 'definition' => null];

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(201);
    expect(sta($response)->body()['unitOfMeasurement'])->toBe([
        'name' => null,
        'symbol' => null,
        'definition' => null,
    ]);
})->group('integration');

// The reference server tolerates an empty unitOfMeasurement object and fills in the blanks;
// we match it — the object is present so it is accepted, and the three keys
// are backfilled to null so the response carries the canonical shape.
it('accepts an empty unitOfMeasurement object and backfills the keys with null', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, $opId);
    $payload['observationType'] = ObservationTypes::TRUTH_OBSERVATION;
    $payload['unitOfMeasurement'] = [];

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(201);
    expect(sta($response)->body()['unitOfMeasurement'])->toBe([
        'name' => null,
        'symbol' => null,
        'definition' => null,
    ]);
})->group('integration');

// A missing key is backfilled to null rather than rejected — the three keys
// are always present in the response even when the client omits one.
it('backfills a missing unitOfMeasurement key with null', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, $opId);
    $payload['unitOfMeasurement'] = ['name' => 'C', 'definition' => 'u'];

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(201);
    expect(sta($response)->body()['unitOfMeasurement'])->toBe([
        'name' => 'C',
        'symbol' => null,
        'definition' => 'u',
    ]);
})->group('integration');

it('accepts a non-OM observationType (list is non-exclusive)', function (): void {
    // reason: § 8.2.4's OM value list is non-exclusive and the field is
    // removed in STA 2.0 — the reference server does not enforce it, nor do we
    // (Geonovum testbed discussion #10).
    [$thingId, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, $opId);
    $payload['observationType'] = 'http://example.org/UnknownType';

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(201);
    expect(sta($response)->body()['observationType'])->toBe('http://example.org/UnknownType');
})->group('integration');

it('returns STA-422 envelope when observedArea is malformed GeoJSON', function (): void {
    [$thingId, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, $opId);
    $payload['observedArea'] = ['type' => 'NotAGeometry', 'coordinates' => []];

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('observedArea.type');
})->group('integration');

it('returns STA-422 envelope when Thing reference does not exist', function (): void {
    [, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload(999_999, $sensorId, $opId);

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('Thing');
})->group('integration');

it('returns STA-422 envelope when Sensor reference does not exist', function (): void {
    [$thingId, , $opId] = makeStoreParents();
    $payload = validStorePayload($thingId, 999_999, $opId);

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('Sensor');
})->group('integration');

it('returns STA-422 envelope when ObservedProperty reference does not exist', function (): void {
    [$thingId, $sensorId] = makeStoreParents();
    $payload = validStorePayload($thingId, $sensorId, 999_999);

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('ObservedProperty');
})->group('integration');

it('returns STA-422 envelope when Thing reference is missing entirely', function (): void {
    [, $sensorId, $opId] = makeStoreParents();
    $payload = validStorePayload(0, $sensorId, $opId);
    unset($payload['Thing']);

    $response = $this->postJson('/v1.1/Datastreams', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('Thing');
})->group('integration');
