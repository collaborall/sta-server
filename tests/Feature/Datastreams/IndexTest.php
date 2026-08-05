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
function makeDatastreamParents(): array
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

    return [$thing, $sensor, $observedProperty];
}

it('returns the OGC collection envelope with zero datastreams', function (): void {
    $response = $this->getJson('/v1.1/Datastreams');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    expect($body)->toHaveKey('value');
    expect(sta($response)->value())->toBeArray()->toBeEmpty();
    expect(sta($response)->iotCount())->toBe(0);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('lists existing datastreams with all OGC keys', function (): void {
    [$thing, $sensor, $observedProperty] = makeDatastreamParents();

    DatastreamFactory::create([
        'name' => 'DS-1',
        'description' => 'Temperature stream',
        'unit_of_measurement' => ['name' => 'Celsius', 'symbol' => '°C', 'definition' => 'https://example.org/c'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $observedProperty->id,
    ]);

    $response = $this->getJson('/v1.1/Datastreams');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value())->toHaveCount(1);

    $row = sta($response)->value()[0];
    expect($row)->toHaveKey('@iot.id');
    expect($row)->toHaveKey('@iot.selfLink');
    expect($row['name'])->toBe('DS-1');
    expect($row['description'])->toBe('Temperature stream');
    expect($row['unitOfMeasurement'])->toBe(['name' => 'Celsius', 'symbol' => '°C', 'definition' => 'https://example.org/c']);
    expect($row['observationType'])->toBe(ObservationTypes::MEASUREMENT);
    // ADR-0010 Option A — derived from Observations, null until STA-008.
    expect($row['phenomenonTime'])->toBeNull();
    expect($row['resultTime'])->toBeNull();
    expect($row['observedArea'])->toBeNull();
    expect($row)->toHaveKey('Thing@iot.navigationLink');
    expect($row)->toHaveKey('Sensor@iot.navigationLink');
    expect($row)->toHaveKey('ObservedProperty@iot.navigationLink');
    expect($row)->toHaveKey('Observations@iot.navigationLink');
    expect($row['@iot.selfLink'])->toEndWith('/Datastreams('.$row['@iot.id'].')');
})->group('integration');

it('emits @iot.nextLink when more pages exist', function (): void {
    [$thing, $sensor, $observedProperty] = makeDatastreamParents();

    for ($i = 0; $i < 5; $i++) {
        DatastreamFactory::create([
            'name' => "DS-$i",
            'description' => "Desc-$i",
            'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
            'observation_type' => ObservationTypes::MEASUREMENT,
            'thing_id' => $thing->id,
            'sensor_id' => $sensor->id,
            'observed_property_id' => $observedProperty->id,
        ]);
    }

    $response = $this->getJson('/v1.1/Datastreams?$top=2&$skip=0');

    $response->assertOk();
    $sta = sta($response);
    $body = $sta->body();
    expect($sta->iotCount())->toBe(5);
    expect($sta->value())->toHaveCount(2);
    expect($body)->toHaveKey('@iot.nextLink');
    expect($sta->iotNextLink())->toContain('$skip=2');
    expect($sta->iotNextLink())->toContain('$top=2');
})->group('integration');

it('does not emit @iot.nextLink on the last page', function (): void {
    [$thing, $sensor, $observedProperty] = makeDatastreamParents();

    DatastreamFactory::create([
        'name' => 'Solo',
        'description' => 'd',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $observedProperty->id,
    ]);

    $response = $this->getJson('/v1.1/Datastreams?$top=10&$skip=0');

    $response->assertOk();
    $body = sta($response)->body();
    expect(sta($response)->iotCount())->toBe(1);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('rejects a non-numeric $top with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Datastreams?$top=abc');

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$top');
})->group('integration');

it('round-trips the create-datastreams migration on pgsql_sta', function (): void {
    $exit = (int) $this->artisan('migrate:rollback', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    $exit = (int) $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'datastreams'",
    );
    $names = array_map(static fn (object $row): string => (string) $row->column_name, $columns);
    sort($names);
    // ADR-0010 — derived fields are NOT stored, so phenomenon_time and
    // result_time do not appear in the column list.
    expect($names)->toBe([
        'created_at',
        'description',
        'id',
        'name',
        'observation_type',
        'observed_area',
        'observed_property_id',
        'properties',
        'sensor_id',
        'thing_id',
        'unit_of_measurement',
        'updated_at',
    ]);
})->group('integration');
