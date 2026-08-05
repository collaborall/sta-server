<?php

declare(strict_types=1);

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
 * @return array{0: Thing, 1: Sensor, 2: ObservedProperty}
 */
function makeOpNestedFixture(): array
{
    $thing = ThingFactory::create(['name' => 'T']);
    $sensor = SensorFactory::create([
        'name' => 'S',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'm',
    ]);
    $observedProperty = ObservedPropertyFactory::create([
        'name' => 'NestedOP',
        'definition' => 'https://example.org/op',
        'description' => 'd',
    ]);

    return [$thing, $sensor, $observedProperty];
}

it('returns Datastreams attached to an ObservedProperty', function (): void {
    [$thing, $sensor, $observedProperty] = makeOpNestedFixture();
    DatastreamFactory::create([
        'name' => 'A',
        'description' => 'd',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $observedProperty->id,
    ]);
    DatastreamFactory::create([
        'name' => 'B',
        'description' => 'd',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $observedProperty->id,
    ]);

    $response = $this->getJson('/v1.1/ObservedProperties('.$observedProperty->id.')/Datastreams');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(2);
    expect(sta($response)->value())->toHaveCount(2);
})->group('integration');

it('returns an empty collection when the ObservedProperty has no Datastreams', function (): void {
    [, , $observedProperty] = makeOpNestedFixture();

    $response = $this->getJson('/v1.1/ObservedProperties('.$observedProperty->id.')/Datastreams');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(0);
    expect(sta($response)->value())->toBeArray()->toBeEmpty();
})->group('integration');

it('returns STA-404 when the parent ObservedProperty does not exist', function (): void {
    $response = $this->getJson('/v1.1/ObservedProperties(999999)/Datastreams');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('ObservedProperties(999999)');
})->group('integration');

it('resolves the named route via route()', function (): void {
    $url = route('sensorthings.ObservedProperties.Datastreams.index', ['id' => 42]);
    expect($url)->toEndWith('/v1.1/ObservedProperties(42)/Datastreams');
})->group('integration');
