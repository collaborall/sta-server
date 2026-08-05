<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\DeviceModel;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Illuminate\Support\Facades\DB;

/**
 * `DeviceModels({id})?$expand=Sensors` must inline each Sensor enriched with
 * the per-model pivot data (`unit_of_measurement`, `name_template`) plus the
 * resolved `ObservedProperty` — the connector's OnboardDevice handler reads
 * these exact keys to materialise one Datastream per device_model_sensors row.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE device_model_sensors, device_model_connector_compat, configurations, device_models, datastreams, observed_properties, sensors RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
    config()->set('sensorthings.odata.expand_max_depth', 2);
    config()->set('sensorthings.odata.expand_default_top', 100);
});

it('inlines Sensors with pivot data and resolved ObservedProperty under $expand=Sensors', function (): void {
    $pressureSensor = SensorFactory::create(['name' => 'Pressure transducer']);
    $flowSensor = SensorFactory::create(['name' => 'Flow meter']);

    $pressureOp = ObservedPropertyFactory::create([
        'name' => 'Pressure', 'definition' => 'http://x/pressure', 'description' => 'p',
    ]);
    $flowOp = ObservedPropertyFactory::create([
        'name' => 'Flow rate', 'definition' => 'http://x/flow', 'description' => 'q',
    ]);

    $model = new DeviceModel;
    $model->fill(['name' => 'Pump model', 'description' => 'two-sensor pump']);
    $model->save();

    $model->sensors()->attach($pressureSensor->id, [
        'observed_property_id' => $pressureOp->id,
        'unit_of_measurement' => json_encode(['name' => 'kilopascal', 'symbol' => 'kPa', 'definition' => 'http://qudt/kPa']),
        'name_template' => '{device} pressure',
    ]);
    $model->sensors()->attach($flowSensor->id, [
        'observed_property_id' => $flowOp->id,
        'unit_of_measurement' => json_encode(['name' => 'cubic metre per hour', 'symbol' => 'm3/h', 'definition' => 'http://qudt/m3h']),
        'name_template' => null,
    ]);

    $response = $this->getJson('/v1.1/DeviceModels('.$model->id.')?$expand=Sensors');

    $response->assertOk();
    $body = sta($response)->body();

    expect($body)->toHaveKey('Sensors');
    expect($body)->not->toHaveKey('Sensors@iot.navigationLink');

    // Inline-expanded collections are bare JSON arrays (OGC § 9.4.3 / reference server),
    // not the top-level `{ @iot.count, value }` envelope.
    /** @var list<array<string, mixed>> $sensors */
    $sensors = $body['Sensors'];
    expect($sensors)->toBeArray()->toHaveCount(2);

    // Index by the resolved ObservedProperty name so ordering doesn't matter.
    $byOp = [];
    foreach ($sensors as $row) {
        /** @var array<string, mixed> $op */
        $op = $row['ObservedProperty'];
        $opName = $op['name'];
        expect($opName)->toBeString();
        /** @var string $opName */
        $byOp[$opName] = $row;
    }

    $pressure = $byOp['Pressure'];
    // @iot.id is the Sensor id, never the pivot id.
    expect($pressure['@iot.id'])->toBe((int) $pressureSensor->id);
    expect($pressure['name'])->toBe('Pressure transducer');
    // unit_of_measurement is a snake_case key carrying a decoded JSON object.
    expect($pressure['unit_of_measurement'])->toBe([
        'name' => 'kilopascal', 'symbol' => 'kPa', 'definition' => 'http://qudt/kPa',
    ]);
    expect($pressure['name_template'])->toBe('{device} pressure');
    /** @var array<string, mixed> $pressureOpInline */
    $pressureOpInline = $pressure['ObservedProperty'];
    expect($pressureOpInline['@iot.id'])->toBe((int) $pressureOp->id);
    expect($pressureOpInline['name'])->toBe('Pressure');

    $flow = $byOp['Flow rate'];
    expect($flow['@iot.id'])->toBe((int) $flowSensor->id);
    expect($flow['unit_of_measurement'])->toBe([
        'name' => 'cubic metre per hour', 'symbol' => 'm3/h', 'definition' => 'http://qudt/m3h',
    ]);
    expect($flow['name_template'])->toBeNull();
    /** @var array<string, mixed> $flowOpInline */
    $flowOpInline = $flow['ObservedProperty'];
    expect($flowOpInline['@iot.id'])->toBe((int) $flowOp->id);
})->group('integration');

it('serialises an empty pivot unit_of_measurement as a JSON object', function (): void {
    $sensor = SensorFactory::create(['name' => 'Bare sensor']);
    $op = ObservedPropertyFactory::create([
        'name' => 'Temp', 'definition' => 'http://x/temp', 'description' => 't',
    ]);

    $model = new DeviceModel;
    $model->fill(['name' => 'Empty-uom model']);
    $model->save();

    $model->sensors()->attach($sensor->id, [
        'observed_property_id' => $op->id,
        'unit_of_measurement' => '{}',
        'name_template' => null,
    ]);

    $response = $this->getJson('/v1.1/DeviceModels('.$model->id.')?$expand=Sensors');

    $response->assertOk();
    // reason: ADR-0006 — an empty Map must serialise as `{}`, not `[]`.
    expect($response->getContent())->toContain('"unit_of_measurement":{}');
})->group('integration');

it('keeps Sensors as a bare nav-link when $expand is absent', function (): void {
    $sensor = SensorFactory::create(['name' => 'Idle sensor']);
    $op = ObservedPropertyFactory::create([
        'name' => 'Temp2', 'definition' => 'http://x/temp2', 'description' => 't',
    ]);

    $model = new DeviceModel;
    $model->fill(['name' => 'Nav-link model']);
    $model->save();
    $model->sensors()->attach($sensor->id, [
        'observed_property_id' => $op->id,
        'unit_of_measurement' => json_encode(['name' => 'C', 'symbol' => 'C', 'definition' => 'http://x']),
        'name_template' => null,
    ]);

    $response = $this->getJson('/v1.1/DeviceModels('.$model->id.')');

    $response->assertOk();
    $body = sta($response)->body();
    expect($body)->not->toHaveKey('Sensors');
    expect($body['Sensors@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/DeviceModels('.$model->id.')/Sensors');
})->group('integration');
