<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Location;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE thing_locations, locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('creates a Location and returns 201 with Location header', function (): void {
    $response = $this->postJson('/v1.1/Locations', [
        'name' => 'Pump pad',
        'description' => 'A freshly created pad',
        'encodingType' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
        'properties' => ['site' => 'A'],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['name'])->toBe('Pump pad');
    expect($body['description'])->toBe('A freshly created pad');
    expect($body['encodingType'])->toBe('application/geo+json');
    expect($body['location']['type'])->toBe('Point');
    expect($body['location']['coordinates'])->toBe([4.89, 52.37]);
    expect($body['properties'])->toBe(['site' => 'A']);
    expect($body)->toHaveKey('@iot.id');
    expect($body)->toHaveKey('@iot.selfLink');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/Locations('.$id.')');

    expect(Location::query()->find($id))->not->toBeNull();
})->group('integration');

it('returns STA-422 envelope when name is missing', function (): void {
    $response = $this->postJson('/v1.1/Locations', [
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('accepts application/vnd.geo+json encodingType (non-exclusive list)', function (): void {
    // regression: the connector seeds Locations with `application/vnd.geo+json`
    // (informatively listed in § 8.2.2). Previously rejected with STA-422 —
    // see Geonovum testbed discussion #10.
    $response = $this->postJson('/v1.1/Locations', [
        'name' => 'Vnd encoding',
        'description' => 'd',
        'encodingType' => 'application/vnd.geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(201);
    expect(sta($response)->body()['encodingType'])->toBe('application/vnd.geo+json');
})->group('integration');

it('returns STA-422 envelope when location is missing', function (): void {
    $response = $this->postJson('/v1.1/Locations', [
        'name' => 'No geometry',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('location');
})->group('integration');

it('returns STA-422 envelope when location lacks type', function (): void {
    $response = $this->postJson('/v1.1/Locations', [
        'name' => 'Missing type',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => ['coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('location.type');
})->group('integration');

it('returns STA-422 envelope when crs declares a non-4326 SRID', function (): void {
    $response = $this->postJson('/v1.1/Locations', [
        'name' => 'Wrong SRID',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => [
            'type' => 'Point',
            'coordinates' => [4.89, 52.37],
            'crs' => ['type' => 'name', 'properties' => ['name' => 'EPSG:28992']],
        ],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('location');
})->group('integration');

it('returns STA-422 envelope when geometry is malformed', function (): void {
    $response = $this->postJson('/v1.1/Locations', [
        'name' => 'Malformed',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => 'not-an-array'],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
})->group('integration');
