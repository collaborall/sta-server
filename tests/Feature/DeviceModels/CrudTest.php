<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\DeviceModel;
use Illuminate\Support\Facades\DB;

/*
 * RQ3 §1.8 — DeviceModel catalogue CRUD via the OGC parentheses grammar.
 * Exercises DeviceModelController + ShapesRq3Entities + the DeviceModel entity.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE device_models, device_model_sensors, configurations, things RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('creates a DeviceModel and returns 201 with a Location header', function (): void {
    $response = $this->postJson('/v1.1/DeviceModels', [
        'name' => 'Acme Pressure Pod',
        'description' => 'Reference pressure logger',
        'configSchema' => ['type' => 'object'],
        'decoderRef' => 'acme/pressure@1',
        'properties' => ['vendor' => 'Acme'],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['name'])->toBe('Acme Pressure Pod');
    expect($body['decoderRef'])->toBe('acme/pressure@1');
    expect($body)->toHaveKey('@iot.id');
    expect($body)->toHaveKey('@iot.selfLink');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/DeviceModels('.$id.')');
    expect(DeviceModel::query()->find($id))->not->toBeNull();
})->group('integration');

it('rejects a DeviceModel without a name with STA-422', function (): void {
    $response = $this->postJson('/v1.1/DeviceModels', [
        'description' => 'Nameless',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('shows a single DeviceModel', function (): void {
    $model = DeviceModel::query()->create([
        'name' => 'Showable',
        'description' => 'shows fine',
        'config_schema' => [],
        'decoder_ref' => null,
        'properties' => [],
    ]);

    $response = $this->getJson('/v1.1/DeviceModels('.$model->id.')');

    $response->assertOk();
    expect(sta($response)->body()['name'])->toBe('Showable');
    expect(sta($response)->iotId())->toBe($model->id);
})->group('integration');

it('returns STA-404 for a missing DeviceModel', function (): void {
    $response = $this->getJson('/v1.1/DeviceModels(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('lists DeviceModels in an OGC envelope', function (): void {
    DeviceModel::query()->create(['name' => 'One', 'config_schema' => [], 'properties' => []]);
    DeviceModel::query()->create(['name' => 'Two', 'config_schema' => [], 'properties' => []]);

    $response = $this->getJson('/v1.1/DeviceModels');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(2);
    expect(sta($response)->value())->toHaveCount(2);
})->group('integration');

it('PATCH partially updates a DeviceModel', function (): void {
    $model = DeviceModel::query()->create([
        'name' => 'Before',
        'description' => 'old',
        'config_schema' => [],
        'properties' => [],
    ]);

    $response = $this->patchJson('/v1.1/DeviceModels('.$model->id.')', [
        'description' => 'updated',
    ]);

    $response->assertOk();
    expect(sta($response)->body()['description'])->toBe('updated');
    expect(sta($response)->body()['name'])->toBe('Before');
})->group('integration');

it('PUT replaces a DeviceModel', function (): void {
    $model = DeviceModel::query()->create([
        'name' => 'Old',
        'description' => 'old',
        'config_schema' => [],
        'properties' => [],
    ]);

    $response = $this->putJson('/v1.1/DeviceModels('.$model->id.')', [
        'name' => 'New',
        'description' => 'new',
        'configSchema' => ['type' => 'object'],
        'properties' => ['k' => 'v'],
    ]);

    $response->assertOk();
    expect(sta($response)->body()['name'])->toBe('New');
})->group('integration');

it('DELETE removes a DeviceModel and echoes @iot.id', function (): void {
    $model = DeviceModel::query()->create(['name' => 'Doomed', 'config_schema' => [], 'properties' => []]);
    $id = $model->id;

    $response = $this->deleteJson('/v1.1/DeviceModels('.$id.')');

    $response->assertOk();
    expect(sta($response)->body()['@iot.id'])->toBe($id);
    expect(DeviceModel::query()->find($id))->toBeNull();
})->group('integration');
