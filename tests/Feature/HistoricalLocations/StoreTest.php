<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE historical_location_locations, historical_locations, thing_locations, locations, things RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('creates a HistoricalLocation and returns 201 with Location header', function (): void {
    $thing = ThingFactory::create(['name' => 'Direct']);
    $locationA = LocationFactory::create([
        'name' => 'Pad A',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response = $this->postJson('/v1.1/HistoricalLocations', [
        'time' => '2026-05-18T10:00:00Z',
        'Thing' => ['@iot.id' => $thing->id],
        'Locations' => [
            ['@iot.id' => $locationA->id],
        ],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body)->toHaveKey('@iot.id');
    expect($body['time'])->toContain('2026-05-18T10:00:00');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/HistoricalLocations('.$id.')');

    $row = HistoricalLocation::query()->with('locations')->find($id);
    expect($row)->not->toBeNull();
    expect($row?->locations)->toHaveCount(1);
})->group('integration');

it('returns STA-422 envelope when time is missing', function (): void {
    $thing = ThingFactory::create(['name' => 'NoTime']);

    $response = $this->postJson('/v1.1/HistoricalLocations', [
        'Thing' => ['@iot.id' => $thing->id],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('time');
})->group('integration');

it('returns STA-422 envelope when Thing.@iot.id references a non-existent Thing', function (): void {
    $response = $this->postJson('/v1.1/HistoricalLocations', [
        'time' => '2026-05-18T10:00:00Z',
        'Thing' => ['@iot.id' => 999999],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('Thing');
})->group('integration');

it('returns STA-422 envelope when Thing is missing entirely', function (): void {
    $response = $this->postJson('/v1.1/HistoricalLocations', [
        'time' => '2026-05-18T10:00:00Z',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
})->group('integration');
