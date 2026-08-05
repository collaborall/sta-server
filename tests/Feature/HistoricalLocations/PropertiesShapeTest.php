<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Tests\Factories\HistoricalLocationFactory;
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

/*
 * OGC 15-078r6 § 8.2.3 deliberately omits `properties` from the
 * HistoricalLocation entity — unlike Thing, Location, Sensor and
 * ObservedProperty, this entity is properties-less. This file asserts that
 * the resource never emits a `properties` key (the inverse of the
 * Map-shape contract locked by ADR-0006 for the other entities).
 */

it('does not emit a properties field on a single HistoricalLocation', function (): void {
    $thing = ThingFactory::create(['name' => 'PL']);
    $row = HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);

    $response = $this->getJson('/v1.1/HistoricalLocations('.$row->id.')');

    $response->assertOk();
    expect(sta($response)->body())->not->toHaveKey('properties');

    $raw = $response->getContent();
    expect($raw)->not->toContain('"properties"');
})->group('integration');

it('does not emit properties on the collection-envelope rows', function (): void {
    $thing = ThingFactory::create(['name' => 'PL2']);
    HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);

    $response = $this->getJson('/v1.1/HistoricalLocations');

    $response->assertOk();
    expect(sta($response)->value()[0])->not->toHaveKey('properties');
})->group('integration');
