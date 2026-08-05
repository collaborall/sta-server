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
function makeUpdateFixture(): array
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
        'name' => 'Original',
        'description' => 'Original desc',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $observedProperty->id,
        'properties' => ['vendor' => 'Acme'],
    ]);

    return [$datastream, $thing, $sensor, $observedProperty];
}

it('PATCH updates only the supplied fields', function (): void {
    [$datastream] = makeUpdateFixture();

    $response = $this->patchJson('/v1.1/Datastreams('.$datastream->id.')', [
        'description' => 'Updated desc',
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Original');
    expect($body['description'])->toBe('Updated desc');
    expect($body['observationType'])->toBe(ObservationTypes::MEASUREMENT);
    expect($body['properties'])->toBe(['vendor' => 'Acme']);
})->group('integration');

it('PATCH can swap observationType', function (): void {
    [$datastream] = makeUpdateFixture();

    $response = $this->patchJson('/v1.1/Datastreams('.$datastream->id.')', [
        'observationType' => ObservationTypes::COUNT_OBSERVATION,
    ]);

    $response->assertOk();
    expect(sta($response)->body()['observationType'])->toBe(ObservationTypes::COUNT_OBSERVATION);
})->group('integration');

it('PATCH on a missing entity returns STA-404', function (): void {
    $response = $this->patchJson('/v1.1/Datastreams(999999)', ['name' => 'X']);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('PATCH accepts a non-OM observationType (list is non-exclusive)', function (): void {
    // reason: not enforced — see Geonovum testbed discussion #10.
    [$datastream] = makeUpdateFixture();

    $response = $this->patchJson('/v1.1/Datastreams('.$datastream->id.')', [
        'observationType' => 'http://example.org/Unknown',
    ]);

    $response->assertOk();
    expect(sta($response)->body()['observationType'])->toBe('http://example.org/Unknown');
})->group('integration');

// OGC 18-088 Table 10 — the unitOfMeasurement keys MAY be null, so a PATCH
// carrying a partial Map is accepted and the omitted keys are backfilled to
// null rather than rejected with STA-422.
it('PATCH backfills omitted unitOfMeasurement keys with null', function (): void {
    [$datastream] = makeUpdateFixture();

    $response = $this->patchJson('/v1.1/Datastreams('.$datastream->id.')', [
        'unitOfMeasurement' => ['name' => 'C'],
    ]);

    $response->assertOk();
    expect(sta($response)->body()['unitOfMeasurement'])->toBe([
        'name' => 'C',
        'symbol' => null,
        'definition' => null,
    ]);
})->group('integration');

it('PATCH accepts an explicit null unitOfMeasurement value', function (): void {
    [$datastream] = makeUpdateFixture();

    $response = $this->patchJson('/v1.1/Datastreams('.$datastream->id.')', [
        'observationType' => ObservationTypes::TRUTH_OBSERVATION,
        'unitOfMeasurement' => ['name' => 'idle | active', 'symbol' => null, 'definition' => null],
    ]);

    $response->assertOk();
    expect(sta($response)->body()['unitOfMeasurement'])->toBe([
        'name' => 'idle | active',
        'symbol' => null,
        'definition' => null,
    ]);
})->group('integration');

it('PATCH can re-target a Thing via inline @iot.id reference', function (): void {
    [$datastream] = makeUpdateFixture();
    $otherThing = ThingFactory::create(['name' => 'Other']);

    $response = $this->patchJson('/v1.1/Datastreams('.$datastream->id.')', [
        'Thing' => ['@iot.id' => $otherThing->id],
    ]);

    $response->assertOk();
    $datastream->refresh();
    expect($datastream->thing_id)->toBe((int) $otherThing->id);
})->group('integration');

it('PATCH rejects a non-existent Thing reference with STA-422', function (): void {
    [$datastream] = makeUpdateFixture();

    $response = $this->patchJson('/v1.1/Datastreams('.$datastream->id.')', [
        'Thing' => ['@iot.id' => 999_999],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('Thing');
})->group('integration');

it('PUT replaces all fields, resetting omitted nullable properties', function (): void {
    [$datastream, $thing, $sensor, $observedProperty] = makeUpdateFixture();

    $response = $this->putJson('/v1.1/Datastreams('.$datastream->id.')', [
        'name' => 'Replaced',
        'description' => 'Replaced desc',
        'unitOfMeasurement' => ['name' => 'Kelvin', 'symbol' => 'K', 'definition' => 'https://example.org/k'],
        'observationType' => ObservationTypes::TRUTH_OBSERVATION,
        'Thing' => ['@iot.id' => $thing->id],
        'Sensor' => ['@iot.id' => $sensor->id],
        'ObservedProperty' => ['@iot.id' => $observedProperty->id],
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Replaced');
    expect($body['description'])->toBe('Replaced desc');
    expect($body['unitOfMeasurement'])->toBe(['name' => 'Kelvin', 'symbol' => 'K', 'definition' => 'https://example.org/k']);
    expect($body['observationType'])->toBe(ObservationTypes::TRUTH_OBSERVATION);
    // properties was omitted on PUT, reset to the OGC Map `{}` shape.
    expect($body['properties'])->toBe([]);
    expect($body['observedArea'])->toBeNull();
})->group('integration');

it('PUT accepts null unitOfMeasurement values for a unitless Datastream', function (): void {
    [$datastream, $thing, $sensor, $observedProperty] = makeUpdateFixture();

    $response = $this->putJson('/v1.1/Datastreams('.$datastream->id.')', [
        'name' => 'Replaced',
        'description' => 'Replaced desc',
        'unitOfMeasurement' => ['name' => null, 'symbol' => null, 'definition' => null],
        'observationType' => ObservationTypes::TRUTH_OBSERVATION,
        'Thing' => ['@iot.id' => $thing->id],
        'Sensor' => ['@iot.id' => $sensor->id],
        'ObservedProperty' => ['@iot.id' => $observedProperty->id],
    ]);

    $response->assertOk();
    expect(sta($response)->body()['unitOfMeasurement'])->toBe([
        'name' => null,
        'symbol' => null,
        'definition' => null,
    ]);
})->group('integration');

it('PUT without required unitOfMeasurement returns STA-422', function (): void {
    [$datastream, $thing, $sensor, $observedProperty] = makeUpdateFixture();

    $response = $this->putJson('/v1.1/Datastreams('.$datastream->id.')', [
        'name' => 'Replaced',
        'description' => 'd',
        'observationType' => ObservationTypes::MEASUREMENT,
        'Thing' => ['@iot.id' => $thing->id],
        'Sensor' => ['@iot.id' => $sensor->id],
        'ObservedProperty' => ['@iot.id' => $observedProperty->id],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('unitOfMeasurement');
})->group('integration');

it('PUT on a missing entity returns STA-404', function (): void {
    [, $thing, $sensor, $observedProperty] = makeUpdateFixture();

    $response = $this->putJson('/v1.1/Datastreams(999999)', [
        'name' => 'X',
        'description' => 'd',
        'unitOfMeasurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observationType' => ObservationTypes::MEASUREMENT,
        'Thing' => ['@iot.id' => $thing->id],
        'Sensor' => ['@iot.id' => $sensor->id],
        'ObservedProperty' => ['@iot.id' => $observedProperty->id],
    ]);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');
