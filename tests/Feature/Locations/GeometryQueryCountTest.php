<?php

declare(strict_types=1);
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;

/*
 * STA-019 / ADR-0014 — lock the geometry read path to one round-trip per
 * controller request, regardless of how many geometry-bearing rows are
 * serialised. Before ADR-0014 the PostGisGeometry cast issued
 * `SELECT ST_AsGeoJSON(?::geometry)` once per attribute access, giving
 * `1 + N` queries for a collection of N rows. The HasGeoJsonGeometryColumns
 * trait now pushes the conversion into the original SELECT, so the count
 * is `1 + (controller-level paging count query)`.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE thing_locations, locations, things, features_of_interest RESTART IDENTITY CASCADE',
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('does not issue per-row ST_AsGeoJSON queries on the Locations listing', function (): void {
    for ($i = 0; $i < 10; $i++) {
        LocationFactory::create([
            'name' => "Loc-$i",
            'encoding_type' => 'application/geo+json',
            'location' => ['type' => 'Point', 'coordinates' => [4.89 + $i * 0.01, 52.37]],
        ]);
    }

    $connection = DB::connection('pgsql_sta');
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $response = $this->getJson('/v1.1/Locations?$top=10');
    $response->assertOk();
    $sta = sta($response);
    expect($sta->iotCount())->toBe(10);
    expect($sta->value())->toHaveCount(10);

    $log = $connection->getQueryLog();
    $connection->disableQueryLog();

    $standalone = array_filter(
        $log,
        static fn (array $entry): bool => is_string($entry['query'] ?? null)
            && str_contains($entry['query'], 'ST_AsGeoJSON(?::geometry)'),
    );

    // reason: pre-ADR-0014 the cast would emit one such query per row
    // (10 here) on top of the controller's SELECT and count queries.
    // The trait inlines the conversion, so the fallback path must not
    // fire for any row.
    expect($standalone)->toHaveCount(0);

    // Belt-and-braces: every emitted GeoJSON value is a full object,
    // proving the inlined ST_AsGeoJSON(locations.location) AS location
    // actually reached the response body.
    foreach ($sta->value() as $row) {
        expect($row['location']['type'])->toBe('Point');
        expect($row['location']['coordinates'])->toBeArray()->toHaveCount(2);
    }
})->group('integration');

it('does not issue per-row ST_AsGeoJSON queries on the FeaturesOfInterest listing', function (): void {
    for ($i = 0; $i < 10; $i++) {
        FeatureOfInterestFactory::create([
            'name' => "FoI-$i",
            'description' => 'd',
            'encoding_type' => 'application/geo+json',
            'feature' => ['type' => 'Point', 'coordinates' => [4.89 + $i * 0.01, 52.37]],
        ]);
    }

    $connection = DB::connection('pgsql_sta');
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $response = $this->getJson('/v1.1/FeaturesOfInterest?$top=10');
    $response->assertOk();
    $sta = sta($response);
    expect($sta->iotCount())->toBe(10);
    expect($sta->value())->toHaveCount(10);

    $log = $connection->getQueryLog();
    $connection->disableQueryLog();

    $standalone = array_filter(
        $log,
        static fn (array $entry): bool => is_string($entry['query'] ?? null)
            && str_contains($entry['query'], 'ST_AsGeoJSON(?::geometry)'),
    );

    expect($standalone)->toHaveCount(0);

    foreach ($sta->value() as $row) {
        expect($row['feature']['type'])->toBe('Point');
        expect($row['feature']['coordinates'])->toBeArray()->toHaveCount(2);
    }
})->group('integration');

it('counts Locations under the HasGeoJsonGeometryColumns trait without erroring', function (): void {
    LocationFactory::create([
        'name' => 'Count-A',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);
    LocationFactory::create([
        'name' => 'Count-B',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.90, 52.37]],
    ]);
    LocationFactory::create([
        'name' => 'Count-C',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.91, 52.37]],
    ]);

    $connection = DB::connection('pgsql_sta');
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $count = Location::query()->count();

    $log = $connection->getQueryLog();
    $connection->disableQueryLog();

    expect($count)->toBe(3);

    // reason: STA-026 lock — Eloquent's aggregate() path
    // (`Builder::count()` → `Builder::aggregate('count')`) stores the
    // aggregate spec on the underlying query and the grammar then emits
    // *only* the aggregate, discarding the prepared SELECT list. The
    // HasGeoJsonGeometryColumns global scope's `addSelect()` therefore
    // does not interfere with the COUNT — the SQL is the canonical
    // `select count(*) as aggregate from "locations"` shape with no
    // trace of the geometry alias. If a future Eloquent or Postgres
    // behaviour change causes the alias to leak into the aggregate
    // SELECT, this assertion fails with a clear signal rather than
    // a silent regression in the controller's `@iot.count` path.
    expect($log)->toHaveCount(1);
    /** @var string $sql */
    $sql = $log[0]['query'];
    expect($sql)
        ->toContain('select count(*)')
        ->and($sql)->not->toContain('ST_AsGeoJSON');
})->group('integration');

it('inlines the GeoJSON conversion in the original SELECT for Locations', function (): void {
    LocationFactory::create([
        'name' => 'pad',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $connection = DB::connection('pgsql_sta');
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    $response = $this->getJson('/v1.1/Locations');
    $response->assertOk();

    $log = $connection->getQueryLog();
    $connection->disableQueryLog();

    $listingSelects = array_filter(
        $log,
        static fn (array $entry): bool => is_string($entry['query'] ?? null)
            && str_contains($entry['query'], 'from "locations"')
            && ! str_contains($entry['query'], 'count(*)'),
    );

    expect($listingSelects)->not->toBeEmpty();
    foreach ($listingSelects as $entry) {
        /** @var string $sql */
        $sql = $entry['query'];
        expect($sql)->toContain('ST_AsGeoJSON("locations"."location")');
    }
})->group('integration');
