<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Configuration;
use Collaborall\TestbedSensordataServer\Entities\DeviceModel;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * RQ3 §1.5/§1.8 — Configuration snapshots. At most one `active` row may exist
 * per thing_id; promoting a row to `active` demotes the others to `inactive`.
 * Exercises ConfigurationController + ConfigurationResource + the entity.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE configurations, device_models, things RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

function aConfigModel(): DeviceModel
{
    return DeviceModel::query()->create(['name' => 'Model', 'config_schema' => [], 'properties' => []]);
}

it('creates a Configuration and returns 201', function (): void {
    $thing = ThingFactory::create(['type' => 'device']);
    $model = aConfigModel();

    $response = $this->postJson('/v1.1/Configurations', [
        'thingId' => $thing->id,
        'deviceModelId' => $model->id,
        'status' => 'created',
        'payload' => ['interval' => 60],
        'schemaSnapshot' => ['type' => 'object'],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();
    expect($body['status'])->toBe('created');
    expect($body['deviceModelId'])->toBe($model->id);
    expect($body['thingId'])->toBe($thing->id);
})->group('integration');

it('rejects a Configuration with an unknown status with STA-422', function (): void {
    $model = aConfigModel();

    $response = $this->postJson('/v1.1/Configurations', [
        'deviceModelId' => $model->id,
        'status' => 'bogus',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
})->group('integration');

it('rejects a Configuration referencing a missing DeviceModel with STA-422', function (): void {
    $response = $this->postJson('/v1.1/Configurations', [
        'deviceModelId' => 999999,
        'status' => 'created',
    ]);

    $response->assertStatus(422);
})->group('integration');

it('demotes a previously active Configuration when a new one is activated', function (): void {
    $thing = ThingFactory::create(['type' => 'device']);
    $model = aConfigModel();

    $first = Configuration::query()->create([
        'thing_id' => $thing->id,
        'device_model_id' => $model->id,
        'status' => 'active',
        'payload' => [],
        'schema_snapshot' => [],
    ]);

    $this->postJson('/v1.1/Configurations', [
        'thingId' => $thing->id,
        'deviceModelId' => $model->id,
        'status' => 'active',
    ])->assertStatus(201);

    expect(Configuration::query()->where('id', $first->id)->value('status'))->toBe('inactive');
})->group('integration');

it('shows, lists, updates and deletes a Configuration', function (): void {
    $model = aConfigModel();
    $config = Configuration::query()->create([
        'thing_id' => null,
        'device_model_id' => $model->id,
        'status' => 'template',
        'payload' => [],
        'schema_snapshot' => [],
    ]);
    $id = $config->id;

    $this->getJson('/v1.1/Configurations('.$id.')')->assertOk();
    $this->getJson('/v1.1/Configurations')->assertOk();

    $patch = $this->patchJson('/v1.1/Configurations('.$id.')', ['status' => 'inactive']);
    $patch->assertOk();
    expect(sta($patch)->body()['status'])->toBe('inactive');

    $this->deleteJson('/v1.1/Configurations('.$id.')')->assertOk();
    expect(Configuration::query()->find($id))->toBeNull();
})->group('integration');
