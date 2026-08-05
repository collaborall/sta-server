<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * RQ3 §1.7/§1.8 — TaskingCapability CRUD. `thing_id` MUST reference a Thing
 * with type='connector'. Exercises TaskingCapabilityController +
 * TaskingCapabilityResource + the entity.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE tasking_capabilities, things RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('creates a TaskingCapability bound to a connector Thing', function (): void {
    $connector = ThingFactory::create(['type' => 'connector']);

    $response = $this->postJson('/v1.1/TaskingCapabilities', [
        'name' => 'Set interval',
        'description' => 'Reconfigure the sampling interval',
        'thingId' => $connector->id,
        'taskingParameters' => ['interval' => ['type' => 'integer']],
        'properties' => ['group' => 'config'],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();
    expect($body['name'])->toBe('Set interval');
    expect($body['thingId'])->toBe($connector->id);

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/TaskingCapabilities('.$id.')');
})->group('integration');

it('rejects a TaskingCapability bound to a non-connector Thing with STA-422', function (): void {
    $device = ThingFactory::create(['type' => 'device']);

    $response = $this->postJson('/v1.1/TaskingCapabilities', [
        'name' => 'Bad',
        'thingId' => $device->id,
        'taskingParameters' => [],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
})->group('integration');

it('rejects a TaskingCapability without a name with STA-422', function (): void {
    $connector = ThingFactory::create(['type' => 'connector']);

    $response = $this->postJson('/v1.1/TaskingCapabilities', [
        'thingId' => $connector->id,
        'taskingParameters' => [],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('shows, lists, updates and deletes a TaskingCapability', function (): void {
    $connector = ThingFactory::create(['type' => 'connector']);
    $cap = TaskingCapability::query()->create([
        'name' => 'Cap',
        'description' => 'd',
        'thing_id' => $connector->id,
        'tasking_parameters' => [],
        'properties' => [],
    ]);
    $id = $cap->id;

    $this->getJson('/v1.1/TaskingCapabilities('.$id.')')->assertOk();
    $this->getJson('/v1.1/TaskingCapabilities')->assertOk();

    $patch = $this->patchJson('/v1.1/TaskingCapabilities('.$id.')', ['name' => 'Renamed']);
    $patch->assertOk();
    expect(sta($patch)->body()['name'])->toBe('Renamed');

    $this->deleteJson('/v1.1/TaskingCapabilities('.$id.')')->assertOk();
    expect(TaskingCapability::query()->find($id))->toBeNull();
})->group('integration');

it('lists TaskingCapabilities nested under a Thing', function (): void {
    $connector = ThingFactory::create(['type' => 'connector']);
    TaskingCapability::query()->create([
        'name' => 'Nested',
        'thing_id' => $connector->id,
        'tasking_parameters' => [],
        'properties' => [],
    ]);

    $response = $this->getJson('/v1.1/Things('.$connector->id.')/TaskingCapabilities');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
})->group('integration');
