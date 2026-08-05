<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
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

it('DELETE removes the entity and echoes @iot.id', function (): void {
    $thing = ThingFactory::create(['name' => 'D']);
    $row = HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);
    $id = (int) $row->id;

    $response = $this->deleteJson('/v1.1/HistoricalLocations('.$id.')');

    $response->assertOk();
    expect(sta($response)->body())->toBe(['@iot.id' => $id]);
    expect(HistoricalLocation::query()->find($id))->toBeNull();
})->group('integration');

it('DELETE on a missing entity returns STA-404', function (): void {
    $response = $this->deleteJson('/v1.1/HistoricalLocations(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');
