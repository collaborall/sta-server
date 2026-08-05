<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Location;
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

/*
 * Locks the `location.type` enum at the FormRequest layer. ADR-0007 documents
 * the `DB::raw(ST_GeomFromGeoJSON(<PDO-quoted>))` write path; if a future PR
 * loosens the type rule back to `['required', 'string']` the cast layer would
 * once again be the only defence between client input and the SQL literal.
 * The same FormRequest pattern lands on FeatureOfInterest (STA-009) so this
 * test guards both surfaces.
 */

it('rejects a SQL-injection-shaped geometry type with STA-422 on POST', function (): void {
    $response = $this->postJson('/v1.1/Locations', [
        'name' => 'Injection attempt',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => [
            'type' => "InvalidGeom'); DROP TABLE locations;--",
            'coordinates' => [4.89, 52.37],
        ],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('location.type');

    // The locations table is still queryable — the injected DROP never executed.
    expect(Location::query()->count())->toBe(0);
})->group('integration');

it('rejects a plain unsupported geometry type with STA-422 on POST', function (): void {
    $response = $this->postJson('/v1.1/Locations', [
        'name' => 'Unknown geometry',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => ['type' => 'Circle', 'coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('location.type');
})->group('integration');

it('rejects a SQL-injection-shaped geometry type on PUT', function (): void {
    $location = LocationFactory::create([
        'name' => 'Existing',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response = $this->putJson('/v1.1/Locations('.$location->id.')', [
        'name' => 'Replaced',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => [
            'type' => "InvalidGeom'); DROP TABLE locations;--",
            'coordinates' => [5.0, 52.0],
        ],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('location.type');

    expect(Location::query()->count())->toBe(1);
})->group('integration');

it('rejects a SQL-injection-shaped geometry type on PATCH', function (): void {
    $location = LocationFactory::create([
        'name' => 'Existing',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response = $this->patchJson('/v1.1/Locations('.$location->id.')', [
        'location' => [
            'type' => "InvalidGeom'); DROP TABLE locations;--",
            'coordinates' => [5.0, 52.0],
        ],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('location.type');

    expect(Location::query()->count())->toBe(1);
})->group('integration');

it('accepts every geometry type listed in the OGC GeoJsonGeometry enum', function (): void {
    $samples = [
        'Point' => [4.0, 52.0],
        'MultiPoint' => [[4.0, 52.0], [4.1, 52.1]],
        'LineString' => [[4.0, 52.0], [4.1, 52.1]],
        'MultiLineString' => [[[4.0, 52.0], [4.1, 52.1]]],
        'Polygon' => [[[0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 0.0]]],
        'MultiPolygon' => [[[[0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 0.0]]]],
    ];

    foreach ($samples as $type => $coordinates) {
        $response = $this->postJson('/v1.1/Locations', [
            'name' => $type.' sample',
            'description' => 'd',
            'encodingType' => 'application/geo+json',
            'location' => ['type' => $type, 'coordinates' => $coordinates],
        ]);

        $response->assertStatus(201, "Failed to create geometry of type {$type}");
    }
})->group('integration');
