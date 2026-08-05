<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE features_of_interest RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/*
 * Locks the `feature.type` enum at the FormRequest layer. ADR-0007
 * documents the `DB::raw(ST_GeomFromGeoJSON(<PDO-quoted>))` write path;
 * if a future PR loosens the type rule back to `['required', 'string']`
 * the cast layer would once again be the only defence between client
 * input and the SQL literal. Mirrors STA-003's
 * Locations\GeometryTypeValidationTest verbatim with the column renamed.
 */

it('rejects a SQL-injection-shaped geometry type with STA-422 on POST', function (): void {
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'name' => 'Injection attempt',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'feature' => [
            'type' => "InvalidGeom'); DROP TABLE features_of_interest;--",
            'coordinates' => [4.89, 52.37],
        ],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('feature.type');

    // The features_of_interest table is still queryable — the injected DROP never executed.
    expect(FeatureOfInterest::query()->count())->toBe(0);
})->group('integration');

it('rejects a plain unsupported geometry type with STA-422 on POST', function (): void {
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'name' => 'Unknown geometry',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'feature' => ['type' => 'Circle', 'coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('feature.type');
})->group('integration');

it('rejects a SQL-injection-shaped geometry type on PUT', function (): void {
    $foi = FeatureOfInterestFactory::create([
        'name' => 'Existing',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response = $this->putJson('/v1.1/FeaturesOfInterest('.$foi->id.')', [
        'name' => 'Replaced',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'feature' => [
            'type' => "InvalidGeom'); DROP TABLE features_of_interest;--",
            'coordinates' => [5.0, 52.0],
        ],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('feature.type');

    expect(FeatureOfInterest::query()->count())->toBe(1);
})->group('integration');

it('rejects a SQL-injection-shaped geometry type on PATCH', function (): void {
    $foi = FeatureOfInterestFactory::create([
        'name' => 'Existing',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response = $this->patchJson('/v1.1/FeaturesOfInterest('.$foi->id.')', [
        'feature' => [
            'type' => "InvalidGeom'); DROP TABLE features_of_interest;--",
            'coordinates' => [5.0, 52.0],
        ],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('feature.type');

    expect(FeatureOfInterest::query()->count())->toBe(1);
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
        $response = $this->postJson('/v1.1/FeaturesOfInterest', [
            'name' => $type.' sample',
            'description' => 'd',
            'encodingType' => 'application/geo+json',
            'feature' => ['type' => $type, 'coordinates' => $coordinates],
        ]);

        $response->assertStatus(201, "Failed to create geometry of type {$type}");
    }
})->group('integration');
