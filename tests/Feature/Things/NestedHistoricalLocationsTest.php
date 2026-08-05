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

it('returns HistoricalLocations attached to a Thing via the relation', function (): void {
    $thing = ThingFactory::create(['name' => 'NestedThing']);
    HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);
    HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T11:00:00Z'),
    ]);

    $response = $this->getJson('/v1.1/Things('.$thing->id.')/HistoricalLocations');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(2);
    expect(sta($response)->value())->toHaveCount(2);
})->group('integration');

it('returns an empty collection when the Thing has no HistoricalLocations', function (): void {
    $thing = ThingFactory::create(['name' => 'NoHistory']);

    $response = $this->getJson('/v1.1/Things('.$thing->id.')/HistoricalLocations');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(0);
    expect(sta($response)->value())->toBeArray()->toBeEmpty();
})->group('integration');

it('returns STA-404 when the parent Thing does not exist', function (): void {
    $response = $this->getJson('/v1.1/Things(999999)/HistoricalLocations');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Things(999999)');
})->group('integration');

it('resolves the named route via route()', function (): void {
    $url = route('sensorthings.Things.HistoricalLocations.index', ['id' => 42]);
    expect($url)->toEndWith('/v1.1/Things(42)/HistoricalLocations');
})->group('integration');
