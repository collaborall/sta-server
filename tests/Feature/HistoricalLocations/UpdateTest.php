<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Tests\Factories\HistoricalLocationFactory;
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

it('PATCH updates the time field only when supplied', function (): void {
    $thing = ThingFactory::create(['name' => 'P']);
    $row = HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);

    $response = $this->patchJson('/v1.1/HistoricalLocations('.$row->id.')', [
        'time' => '2026-05-18T11:30:00Z',
    ]);

    $response->assertOk();
    expect(sta($response)->body()['time'])->toContain('2026-05-18T11:30:00');
})->group('integration');

it('PATCH on a missing entity returns STA-404', function (): void {
    $response = $this->patchJson('/v1.1/HistoricalLocations(999999)', ['time' => '2026-05-18T10:00:00Z']);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('PATCH with invalid time returns STA-422', function (): void {
    $thing = ThingFactory::create(['name' => 'P2']);
    $row = HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);

    $response = $this->patchJson('/v1.1/HistoricalLocations('.$row->id.')', [
        'time' => 'not-a-date',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('time');
})->group('integration');

it('PUT replaces all fields including the Locations pivot snapshot', function (): void {
    $thing = ThingFactory::create(['name' => 'PUT']);
    $other = ThingFactory::create(['name' => 'Other']);
    $locationA = LocationFactory::create([
        'name' => 'A',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);
    $row = HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);

    $response = $this->putJson('/v1.1/HistoricalLocations('.$row->id.')', [
        'time' => '2026-05-18T12:00:00Z',
        'Thing' => ['@iot.id' => $other->id],
        'Locations' => [['@iot.id' => $locationA->id]],
    ]);

    $response->assertOk();
    expect(sta($response)->body()['time'])->toContain('2026-05-18T12:00:00');

    $refreshed = HistoricalLocation::query()->with('locations')->find($row->id);
    expect($refreshed?->thing_id)->toBe((int) $other->id);
    expect($refreshed?->locations)->toHaveCount(1);
})->group('integration');

it('PUT without required time returns STA-422', function (): void {
    $thing = ThingFactory::create(['name' => 'P3']);
    $row = HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);

    $response = $this->putJson('/v1.1/HistoricalLocations('.$row->id.')', [
        'Thing' => ['@iot.id' => $thing->id],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('time');
})->group('integration');
