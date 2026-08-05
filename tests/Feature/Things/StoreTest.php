<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Thing;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('creates a Thing and returns 201 with Location header', function (): void {
    $response = $this->postJson('/v1.1/Things', [
        'name' => 'NewThing',
        'description' => 'A freshly created thing',
        'properties' => ['serial' => 'NT-001'],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['name'])->toBe('NewThing');
    expect($body['description'])->toBe('A freshly created thing');
    expect($body['properties'])->toBe(['serial' => 'NT-001']);
    expect($body)->toHaveKey('@iot.id');
    expect($body)->toHaveKey('@iot.selfLink');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/Things('.$id.')');

    expect(Thing::query()->find($id))->not->toBeNull();
})->group('integration');

it('returns STA-422 envelope when name is missing', function (): void {
    $response = $this->postJson('/v1.1/Things', [
        'description' => 'no name supplied',
    ]);

    $response->assertStatus(422);
    $sta = sta($response);
    $body = $sta->body();
    expect($sta->errorCode())->toBe('STA-422');
    expect($sta->errorTarget())->toBe('name');
    expect($body)->not->toHaveKey('errors');
    expect($body)->not->toHaveKey('message');
})->group('integration');

it('returns STA-422 envelope when name is too long', function (): void {
    $response = $this->postJson('/v1.1/Things', [
        'name' => str_repeat('x', 300),
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('accepts a Thing with neither description nor properties', function (): void {
    $response = $this->postJson('/v1.1/Things', [
        'name' => 'MinimalThing',
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();
    expect($body['name'])->toBe('MinimalThing');
    expect($body['description'])->toBeNull();
})->group('integration');
