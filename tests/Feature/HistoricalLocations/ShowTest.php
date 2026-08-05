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

it('returns a single HistoricalLocation in the OGC entity envelope', function (): void {
    $thing = ThingFactory::create(['name' => 'Vessel-Y']);
    $row = HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);

    $response = $this->getJson('/v1.1/HistoricalLocations('.$row->id.')');

    $response->assertOk();
    $body = sta($response)->body();

    $id = (int) $row->id;
    expect(sta($response)->iotId())->toBe($id);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/HistoricalLocations('.$id.')');
    expect($body['time'])->toContain('2026-05-18T10:00:00');
    expect($body['Thing@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/HistoricalLocations('.$id.')/Thing');
    expect($body['Locations@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/HistoricalLocations('.$id.')/Locations');
})->group('integration');

it('returns STA-404 envelope when the HistoricalLocation does not exist', function (): void {
    $response = $this->getJson('/v1.1/HistoricalLocations(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('HistoricalLocations(999999)');
})->group('integration');

it('rejects malformed ids at the routing layer', function (): void {
    $response = $this->getJson('/v1.1/HistoricalLocations(abc)');

    $response->assertStatus(405);
})->group('integration');
