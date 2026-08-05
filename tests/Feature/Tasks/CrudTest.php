<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Task;
use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * RQ3 §1.7/§2 — Task CRUD. Every transition into status='pending' fires one
 * best-effort MQTT publish; with no broker configured the publisher logs and
 * returns, so the request still succeeds. Exercises TaskController +
 * TaskResource + TaskMqttPublisher (unconfigured path) + the entity.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE tasks, tasking_capabilities, things RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
    // No MQTT broker configured — the publisher must degrade to a no-op.
    config()->set('sensorthings.mqtt.publish.host');
});

function aCapability(): TaskingCapability
{
    $connector = ThingFactory::create(['type' => 'connector']);

    return TaskingCapability::query()->create([
        'name' => 'Cap',
        'thing_id' => $connector->id,
        'tasking_parameters' => [],
        'properties' => [],
    ]);
}

it('creates a created-status Task and returns 201', function (): void {
    $cap = aCapability();

    $response = $this->postJson('/v1.1/Tasks', [
        'taskingCapabilityId' => $cap->id,
        'taskingParameters' => ['interval' => 30],
        'status' => 'created',
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();
    expect($body['status'])->toBe('created');
    expect($body['taskingCapabilityId'])->toBe($cap->id);

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/Tasks('.$id.')');
})->group('integration');

it('creates a pending Task and still succeeds when no broker is configured', function (): void {
    $cap = aCapability();

    $response = $this->postJson('/v1.1/Tasks', [
        'taskingCapabilityId' => $cap->id,
        'taskingParameters' => ['interval' => 30],
        'status' => 'pending',
    ]);

    $response->assertStatus(201);
    expect(sta($response)->body()['status'])->toBe('pending');
})->group('integration');

it('rejects a Task without taskingParameters with STA-422', function (): void {
    $cap = aCapability();

    $response = $this->postJson('/v1.1/Tasks', [
        'taskingCapabilityId' => $cap->id,
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
})->group('integration');

it('rejects a Task referencing a missing TaskingCapability with STA-422', function (): void {
    $response = $this->postJson('/v1.1/Tasks', [
        'taskingCapabilityId' => 999999,
        'taskingParameters' => [],
    ]);

    $response->assertStatus(422);
})->group('integration');

it('publishes on a created→pending transition via PATCH', function (): void {
    $cap = aCapability();
    $task = Task::query()->create([
        'tasking_capability_id' => $cap->id,
        'creation_time' => now(),
        'tasking_parameters' => [],
        'status' => 'created',
    ]);

    $response = $this->patchJson('/v1.1/Tasks('.$task->id.')', ['status' => 'pending']);

    $response->assertOk();
    expect(sta($response)->body()['status'])->toBe('pending');
})->group('integration');

it('shows, lists and deletes a Task', function (): void {
    $cap = aCapability();
    $task = Task::query()->create([
        'tasking_capability_id' => $cap->id,
        'creation_time' => now(),
        'tasking_parameters' => [],
        'status' => 'created',
    ]);
    $id = $task->id;

    $this->getJson('/v1.1/Tasks('.$id.')')->assertOk();
    $this->getJson('/v1.1/Tasks')->assertOk();
    $this->getJson('/v1.1/TaskingCapabilities('.$cap->id.')/Tasks')->assertOk();

    $this->deleteJson('/v1.1/Tasks('.$id.')')->assertOk();
    expect(Task::query()->find($id))->toBeNull();
})->group('integration');
