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

it('returns a single Thing in the OGC entity envelope', function (): void {
    $thing = ThingFactory::create([
        'name' => 'Vessel-A',
        'description' => 'Demo vessel',
        'properties' => ['serial' => 'V-001'],
    ]);

    $response = $this->getJson('/v1.1/Things('.$thing->id.')');

    $response->assertOk();
    $body = sta($response)->body();

    expect(sta($response)->iotId())->toBe((int) $thing->id);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/Things('.$thing->id.')');
    expect($body['name'])->toBe('Vessel-A');
    expect($body['description'])->toBe('Demo vessel');
    expect($body['properties'])->toBe(['serial' => 'V-001']);
    expect($body['Datastreams@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/Things('.$thing->id.')/Datastreams');
    expect($body['HistoricalLocations@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/Things('.$thing->id.')/HistoricalLocations');
    expect($body['Locations@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/Things('.$thing->id.')/Locations');
})->group('integration');

it('returns STA-404 envelope when the entity does not exist', function (): void {
    $response = $this->getJson('/v1.1/Things(999999)');

    $response->assertStatus(404);

    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Things(999999)');
})->group('integration');

it('rejects malformed ids at the routing layer', function (): void {
    $response = $this->getJson('/v1.1/Things(abc)');

    // The (id) parentheses route is constrained to digits. The CORS OPTIONS
    // catch-all still matches the URI, so Laravel returns 405 (method not
    // allowed) rather than 404. Either status rejects the malformed id.
    $response->assertStatus(405);
})->group('integration');
