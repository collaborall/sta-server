<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;

/**
 * Spatial `$filter` geo-functions end-to-end against the real PostGIS
 * `locations` / `features_of_interest` tables on `pgsql_sta`.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.5 (Geospatial functions). Verifies the
 * supported surface — `geo.intersects`, `st_intersects`, `st_within`,
 * `geo.distance <op> N` — and the negative paths (geo-function on a
 * non-geometry property, malformed WKT, injection attempt) all map to
 * STA-400, never a 500.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE observations, features_of_interest, thing_locations, locations, things RESTART IDENTITY CASCADE',
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');

    // A point inside a small box around Amsterdam (≈ 4.9, 52.37) and one far
    // away in Rotterdam (≈ 4.48, 51.92) so the polygon / distance predicates
    // partition them cleanly.
    LocationFactory::create([
        'name' => 'Amsterdam',
        'location' => ['type' => 'Point', 'coordinates' => [4.90, 52.37]],
    ]);
    LocationFactory::create([
        'name' => 'Rotterdam',
        'location' => ['type' => 'Point', 'coordinates' => [4.48, 51.92]],
    ]);
});

// A polygon covering the Amsterdam area but not Rotterdam.
$amsterdamBox = 'POLYGON((4.8 52.3, 5.0 52.3, 5.0 52.45, 4.8 52.45, 4.8 52.3))';

it('filters Locations with geo.intersects (point in polygon)', function () use ($amsterdamBox): void {
    $filter = "geo.intersects(location, geography'SRID=4326;{$amsterdamBox}')";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe('Amsterdam');
})->group('integration');

it('filters Locations with st_intersects (case-insensitive, no SRID prefix)', function () use ($amsterdamBox): void {
    $filter = "ST_Intersects(location, geography'{$amsterdamBox}')";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe('Amsterdam');
})->group('integration');

it('filters Locations with st_within (point within polygon)', function () use ($amsterdamBox): void {
    $filter = "st_within(location, geometry'{$amsterdamBox}')";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe('Amsterdam');
})->group('integration');

it('filters Locations with geo.distance lt N (metres)', function (): void {
    // ~5 km around the Amsterdam point picks up Amsterdam only; Rotterdam is
    // ~60 km away.
    $filter = "geo.distance(location, geography'POINT(4.90 52.37)') lt 5000";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe('Amsterdam');
})->group('integration');

it('composes a geo-function with a scalar predicate via and', function () use ($amsterdamBox): void {
    $filter = "geo.intersects(location, geography'{$amsterdamBox}') and name eq 'Amsterdam'";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
})->group('integration');

it('applies geo-functions on FeaturesOfInterest.feature', function () use ($amsterdamBox): void {
    FeatureOfInterestFactory::create([
        'name' => 'FoI-Amsterdam',
        'feature' => ['type' => 'Point', 'coordinates' => [4.90, 52.37]],
    ]);
    FeatureOfInterestFactory::create([
        'name' => 'FoI-Rotterdam',
        'feature' => ['type' => 'Point', 'coordinates' => [4.48, 51.92]],
    ]);

    $filter = "geo.intersects(feature, geography'{$amsterdamBox}')";

    $response = $this->getJson('/v1.1/FeaturesOfInterest?'.http_build_query(['$filter' => $filter]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe('FoI-Amsterdam');
})->group('integration');

it('rejects a geo-function on a non-geometry property with STA-400', function (): void {
    $filter = "geo.intersects(name, geography'POINT(4.9 52.37)')";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$filter');
})->group('integration');

it('rejects a geo-function on an entity without geometry with STA-400', function (): void {
    // Things has no geometry column → the geometry allowlist is empty → the
    // property resolution fails before any SQL is emitted.
    $filter = "geo.intersects(location, geography'POINT(4.9 52.37)')";

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => $filter]));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
})->group('integration');

it('rejects malformed WKT with STA-400 (not 500)', function (): void {
    $filter = "geo.intersects(location, geography'NOT A REAL GEOMETRY')";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
})->group('integration');

it('rejects an unknown geo-function name with STA-400', function (): void {
    $filter = "geo.touches(location, geography'POINT(4.9 52.37)')";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
})->group('integration');

it('rejects wrong argument count with STA-400', function (): void {
    $filter = 'geo.intersects(location)';

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
})->group('integration');

it('rejects geo.distance compared to a non-number with STA-400', function (): void {
    $filter = "geo.distance(location, geography'POINT(4.9 52.37)') lt 'x'";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $filter]));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
})->group('integration');
