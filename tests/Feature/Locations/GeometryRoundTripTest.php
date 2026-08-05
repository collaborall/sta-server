<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

/*
 * Locks the PostGIS↔GeoJSON round-trip contract documented in ADR-0007.
 *
 * The geometry pipeline crosses three encodings:
 *
 *   client GeoJSON  →  ST_GeomFromGeoJSON  →  PostGIS binary
 *   PostGIS binary  →  ST_AsGeoJSON         →  client GeoJSON
 *
 * Each test below verifies that the literal coordinates emitted on GET
 * match the literal coordinates supplied on POST. Coordinate precision is
 * preserved by PostGIS for values inside double-precision range, which the
 * testbed payloads always are.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE thing_locations, locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('round-trips a Point geometry byte-identically', function (): void {
    $point = ['type' => 'Point', 'coordinates' => [4.89, 52.37]];

    $store = $this->postJson('/v1.1/Locations', [
        'name' => 'Point pad',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => $point,
    ]);
    $store->assertStatus(201);
    $id = sta($store)->iotId();

    $show = $this->getJson('/v1.1/Locations('.$id.')');
    $show->assertOk();

    expect(sta($show)->body()['location']['type'])->toBe('Point');
    expect(sta($show)->body()['location']['coordinates'])->toBe([4.89, 52.37]);
})->group('integration');

it('round-trips a Polygon geometry', function (): void {
    $polygon = [
        'type' => 'Polygon',
        'coordinates' => [[
            [4.0, 52.0],
            [5.0, 52.0],
            [5.0, 53.0],
            [4.0, 53.0],
            [4.0, 52.0],
        ]],
    ];

    $store = $this->postJson('/v1.1/Locations', [
        'name' => 'Polygon pad',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => $polygon,
    ]);
    $store->assertStatus(201);
    $id = sta($store)->iotId();

    $show = $this->getJson('/v1.1/Locations('.$id.')');

    expect(sta($show)->body()['location']['type'])->toBe('Polygon');
    expect(sta($show)->body()['location']['coordinates'])->toBe($polygon['coordinates']);
})->group('integration');

it('round-trips a MultiPolygon geometry', function (): void {
    $multi = [
        'type' => 'MultiPolygon',
        'coordinates' => [
            [[
                [0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 1.0], [0.0, 0.0],
            ]],
            [[
                [10.0, 10.0], [11.0, 10.0], [11.0, 11.0], [10.0, 11.0], [10.0, 10.0],
            ]],
        ],
    ];

    $store = $this->postJson('/v1.1/Locations', [
        'name' => 'MultiPolygon pad',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'location' => $multi,
    ]);
    $store->assertStatus(201);
    $id = sta($store)->iotId();

    $show = $this->getJson('/v1.1/Locations('.$id.')');

    expect(sta($show)->body()['location']['type'])->toBe('MultiPolygon');
    expect(sta($show)->body()['location']['coordinates'])->toBe($multi['coordinates']);
})->group('integration');

it('confirms the locations.location column carries a GIST index after migrate', function (): void {
    /** @var array<int, object{indexname?: string}> $rows */
    $rows = DB::connection('pgsql_sta')->select(
        "SELECT indexname FROM pg_indexes WHERE tablename = 'locations'",
    );
    $names = array_map(static fn (object $row): string => (string) ($row->indexname ?? ''), $rows);

    expect($names)->toContain('locations_location_gix');
})->group('integration');
