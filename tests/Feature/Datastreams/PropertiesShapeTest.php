<?php

declare(strict_types=1);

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
function makePropsShapeParents(): array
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

/*
 * OGC 15-078r6 § 8.2.4 defines `properties` as a JSON Map. An empty value
 * must serialise as `{}`, not `[]`. ADR-0006 locks the Map shape across
 * every entity carrying a `properties` field — this file is the equivalent
 * regression for Datastream. We assert against the raw response body
 * because PHP's json_decode cannot distinguish `{}` from `[]` once both
 * have collapsed to an empty associative array.
 */

it('serialises an unset properties Map as {} when fetched after creation', function (): void {
    [$thingId, $sensorId, $opId] = makePropsShapeParents();

    $store = $this->postJson('/v1.1/Datastreams', [
        'name' => 'EmptyProps',
        'description' => 'd',
        'unitOfMeasurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observationType' => ObservationTypes::MEASUREMENT,
        'Thing' => ['@iot.id' => $thingId],
        'Sensor' => ['@iot.id' => $sensorId],
        'ObservedProperty' => ['@iot.id' => $opId],
    ]);

    $store->assertStatus(201);
    $id = sta($store)->iotId();

    $show = $this->getJson('/v1.1/Datastreams('.$id.')');
    $show->assertOk();

    $raw = $show->getContent();

    expect($raw)->toContain('"properties":{}');
    expect($raw)->not->toContain('"properties":[]');
    expect($raw)->not->toContain('"properties":null');
})->group('integration');

it('serialises an explicit empty properties Map as {} on POST response', function (): void {
    [$thingId, $sensorId, $opId] = makePropsShapeParents();

    $response = $this->postJson('/v1.1/Datastreams', [
        'name' => 'ExplicitEmpty',
        'description' => 'd',
        'unitOfMeasurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observationType' => ObservationTypes::MEASUREMENT,
        'properties' => [],
        'Thing' => ['@iot.id' => $thingId],
        'Sensor' => ['@iot.id' => $sensorId],
        'ObservedProperty' => ['@iot.id' => $opId],
    ]);

    $response->assertStatus(201);

    $raw = $response->getContent();

    expect($raw)->toContain('"properties":{}');
    expect($raw)->not->toContain('"properties":[]');
})->group('integration');

it('still serialises a populated properties Map as a JSON object', function (): void {
    [$thingId, $sensorId, $opId] = makePropsShapeParents();

    $store = $this->postJson('/v1.1/Datastreams', [
        'name' => 'Populated',
        'description' => 'd',
        'unitOfMeasurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observationType' => ObservationTypes::MEASUREMENT,
        'properties' => ['site' => 'A'],
        'Thing' => ['@iot.id' => $thingId],
        'Sensor' => ['@iot.id' => $sensorId],
        'ObservedProperty' => ['@iot.id' => $opId],
    ]);

    $store->assertStatus(201);
    $id = sta($store)->iotId();

    $show = $this->getJson('/v1.1/Datastreams('.$id.')');
    $show->assertOk();

    $raw = $show->getContent();

    expect($raw)->toContain('"properties":{"site":"A"}');
})->group('integration');

it('always emits unitOfMeasurement as the three-key Map shape', function (): void {
    [$thingId, $sensorId, $opId] = makePropsShapeParents();

    $store = $this->postJson('/v1.1/Datastreams', [
        'name' => 'UoM',
        'description' => 'd',
        'unitOfMeasurement' => ['name' => 'Celsius', 'symbol' => '°C', 'definition' => 'https://example.org/c'],
        'observationType' => ObservationTypes::MEASUREMENT,
        'Thing' => ['@iot.id' => $thingId],
        'Sensor' => ['@iot.id' => $sensorId],
        'ObservedProperty' => ['@iot.id' => $opId],
    ]);

    $store->assertStatus(201);
    $body = sta($store)->body();
    expect($body['unitOfMeasurement'])->toHaveKeys(['name', 'symbol', 'definition']);
    expect($body['unitOfMeasurement']['name'])->toBe('Celsius');
    expect($body['unitOfMeasurement']['symbol'])->toBe('°C');
    expect($body['unitOfMeasurement']['definition'])->toBe('https://example.org/c');
})->group('integration');
