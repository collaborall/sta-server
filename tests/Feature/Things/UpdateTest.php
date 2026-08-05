<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('PATCH updates only the supplied fields', function (): void {
    $thing = ThingFactory::create([
        'name' => 'Original',
        'description' => 'Original description',
        'properties' => ['serial' => 'O-001'],
    ]);

    $response = $this->patchJson('/v1.1/Things('.$thing->id.')', [
        'description' => 'Updated description',
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Original');
    expect($body['description'])->toBe('Updated description');
    expect($body['properties'])->toBe(['serial' => 'O-001']);

    $thing->refresh();
    expect($thing->name)->toBe('Original');
    expect($thing->description)->toBe('Updated description');
})->group('integration');

it('PATCH on a missing entity returns STA-404', function (): void {
    $response = $this->patchJson('/v1.1/Things(999999)', ['name' => 'X']);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('PATCH with invalid name returns STA-422', function (): void {
    $thing = ThingFactory::create(['name' => 'X']);

    $response = $this->patchJson('/v1.1/Things('.$thing->id.')', [
        'name' => '',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('PUT replaces all fields including the omitted nullable ones', function (): void {
    $thing = ThingFactory::create([
        'name' => 'Original',
        'description' => 'Old description',
        'properties' => ['serial' => 'O-001'],
    ]);

    $response = $this->putJson('/v1.1/Things('.$thing->id.')', [
        'name' => 'Replaced',
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Replaced');
    expect($body['description'])->toBeNull();

    $thing->refresh();
    expect($thing->name)->toBe('Replaced');
    expect($thing->description)->toBeNull();
    expect($thing->properties)->toBeNull();
})->group('integration');

it('PUT without required name returns STA-422', function (): void {
    $thing = ThingFactory::create(['name' => 'X']);

    $response = $this->putJson('/v1.1/Things('.$thing->id.')', [
        'description' => 'no name',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');
