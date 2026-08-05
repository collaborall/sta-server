<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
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

it('returns HistoricalLocations that include a given Location in their snapshot', function (): void {
    $thing = ThingFactory::create(['name' => 'T']);
    $location = LocationFactory::create([
        'name' => 'L',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);
    $row = HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);
    $row->locations()->attach($location->id);

    $response = $this->getJson('/v1.1/Locations('.$location->id.')/HistoricalLocations');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value())->toHaveCount(1);
})->group('integration');

it('returns an empty collection when the Location has no HistoricalLocations', function (): void {
    $location = LocationFactory::create([
        'name' => 'Lonely',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    $response = $this->getJson('/v1.1/Locations('.$location->id.')/HistoricalLocations');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(0);
    expect(sta($response)->value())->toBeArray()->toBeEmpty();
})->group('integration');

it('returns STA-404 when the parent Location does not exist', function (): void {
    $response = $this->getJson('/v1.1/Locations(999999)/HistoricalLocations');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Locations(999999)');
})->group('integration');

it('resolves the named route via route()', function (): void {
    $url = route('sensorthings.Locations.HistoricalLocations.index', ['id' => 42]);
    expect($url)->toEndWith('/v1.1/Locations(42)/HistoricalLocations');
})->group('integration');
