<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Exceptions\ValidationException as StaValidationException;
use Collaborall\TestbedSensordataServer\Support\Casts\PostGisGeometry;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;

/*
 * Locks the PostGIS↔GeoJSON contract documented in ADR-0007. The cast is
 * shared with FeatureOfInterest in STA-009, so the cases below are the
 * authoritative spec for any future geometry attribute.
 */

function postGisModel(): Model
{
    return new class extends Model {};
}

it('get() returns null when the raw value is null or empty', function (): void {
    $cast = new PostGisGeometry;

    expect($cast->get(postGisModel(), 'location', null, []))->toBeNull();
    expect($cast->get(postGisModel(), 'location', '', []))->toBeNull();
});

it('get() passes through an already-decoded array', function (): void {
    $cast = new PostGisGeometry;
    $geo = ['type' => 'Point', 'coordinates' => [4.89, 52.37]];

    expect($cast->get(postGisModel(), 'location', $geo, []))->toBe($geo);
});

it('set() returns null when value is null', function (): void {
    $cast = new PostGisGeometry;

    expect($cast->set(postGisModel(), 'location', null, []))->toBeNull();
});

it('set() rejects unsupported scalar input with STA-422', function (): void {
    $cast = new PostGisGeometry;

    expect(fn (): mixed => $cast->set(postGisModel(), 'location', 42, []))
        ->toThrow(StaValidationException::class);
});

it('set() rejects an invalid JSON string', function (): void {
    $cast = new PostGisGeometry;

    expect(fn (): mixed => $cast->set(postGisModel(), 'location', '{not json', []))
        ->toThrow(StaValidationException::class);
});

it('set() rejects a JSON string that does not decode to an object', function (): void {
    $cast = new PostGisGeometry;

    expect(fn (): mixed => $cast->set(postGisModel(), 'location', '"point"', []))
        ->toThrow(StaValidationException::class);
});

it('set() rejects a crs that declares a non-4326 SRID', function (): void {
    $cast = new PostGisGeometry;
    $geo = [
        'type' => 'Point',
        'coordinates' => [4.89, 52.37],
        'crs' => ['type' => 'name', 'properties' => ['name' => 'EPSG:28992']],
    ];

    expect(fn (): mixed => $cast->set(postGisModel(), 'location', $geo, []))
        ->toThrow(StaValidationException::class);
});

it('set() accepts each documented spelling of EPSG:4326 without raising', function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('Reaching the live PDO connection requires pdo_pgsql.');
    }

    $cast = new PostGisGeometry;
    $names = [
        'EPSG:4326',
        'urn:ogc:def:crs:EPSG::4326',
        'urn:ogc:def:crs:OGC:1.3:CRS84',
        'http://www.opengis.net/def/crs/EPSG/0/4326',
    ];

    foreach ($names as $name) {
        $expr = $cast->set(postGisModel(), 'location', [
            'type' => 'Point',
            'coordinates' => [4.89, 52.37],
            'crs' => ['type' => 'name', 'properties' => ['name' => $name]],
        ], []);

        expect($expr)->toBeInstanceOf(Expression::class);
    }
})->group('integration');

it('set() emits a ST_GeomFromGeoJSON expression for a Point', function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('Building the Expression requires pdo_pgsql for PDO::quote.');
    }

    $cast = new PostGisGeometry;
    $result = $cast->set(postGisModel(), 'location', [
        'type' => 'Point', 'coordinates' => [4.89, 52.37],
    ], []);

    expect($result)->toBeInstanceOf(Expression::class);
    /** @var Expression $result */
    $sql = (string) $result->getValue(DB::connection('pgsql_sta')->getQueryGrammar());
    expect($sql)->toStartWith('ST_GeomFromGeoJSON(');
    expect($sql)->toContain('"type":"Point"');
    expect($sql)->toContain('4.89');
})->group('integration');

it('round-trips a Point geometry through the live database', function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE thing_locations, locations, things RESTART IDENTITY CASCADE');

    $location = LocationFactory::create([
        'name' => 'cast-rt',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $fresh = Location::query()->find($location->id);
    expect($fresh)->not->toBeNull();
    /** @var Location $fresh */
    expect($fresh->location)->toBe(['type' => 'Point', 'coordinates' => [4.89, 52.37]]);
})->group('integration');
