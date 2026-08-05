<?php

declare(strict_types=1);
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE thing_locations, locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('returns a single Location in the OGC entity envelope', function (): void {
    $location = LocationFactory::create([
        'name' => 'Vessel pad',
        'description' => 'Demo pad',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
        'properties' => ['site' => 'A'],
    ]);

    $response = $this->getJson('/v1.1/Locations('.$location->id.')');

    $response->assertOk();
    $body = sta($response)->body();

    $id = (int) $location->id;
    expect(sta($response)->iotId())->toBe($id);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/Locations('.$id.')');
    expect($body['name'])->toBe('Vessel pad');
    expect($body['description'])->toBe('Demo pad');
    expect($body['encodingType'])->toBe('application/geo+json');
    expect($body['location']['type'])->toBe('Point');
    expect($body['location']['coordinates'])->toBe([4.89, 52.37]);
    expect($body['properties'])->toBe(['site' => 'A']);
    expect($body['Things@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/Locations('.$id.')/Things');
    expect($body['HistoricalLocations@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/Locations('.$id.')/HistoricalLocations');
})->group('integration');

it('exposes a working HistoricalLocations navigation link', function (): void {
    // OGC 15-078r6 § 8.2.2 — `HistoricalLocations@iot.navigationLink` must
    // appear on every Location response. STA-004 closes the previous
    // STA-003 carryover (target endpoint used to 404); the endpoint now
    // returns the empty collection envelope for Locations with no history.
    $location = LocationFactory::create([
        'name' => 'HL guard',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    $body = sta($this->getJson('/v1.1/Locations('.$location->id.')'))->body();

    expect($body['HistoricalLocations@iot.navigationLink'])->toBeString();
    expect($body['HistoricalLocations@iot.navigationLink'])->toContain('/Locations('.$location->id.')/HistoricalLocations');

    $hit = $this->getJson('/v1.1/Locations('.$location->id.')/HistoricalLocations');
    expect($hit->status())->toBe(200);
    $body = sta($hit)->body();
    expect($body)->toHaveKey('@iot.count');
    expect(sta($hit)->iotCount())->toBe(0);
})->group('integration');

it('returns STA-404 envelope when the Location does not exist', function (): void {
    $response = $this->getJson('/v1.1/Locations(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Locations(999999)');
})->group('integration');

it('rejects malformed ids at the routing layer', function (): void {
    $response = $this->getJson('/v1.1/Locations(abc)');

    $response->assertStatus(405);
})->group('integration');
