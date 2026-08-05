<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Support\Concerns\HasGeoJsonGeometryColumns;
use Illuminate\Database\Eloquent\Model;

/*
 * STA-032 — the trait's default (no-override) path was uncovered because
 * every production adopter (`Location`, `FeatureOfInterest`) declares a
 * non-empty `geoJsonGeometryColumns()`. Locking the no-op contract here
 * makes sure a future model that mounts the trait without an override
 * neither errors out nor injects a stray `ST_AsGeoJSON` alias into its
 * SQL.
 */

/**
 * Test-only fake adopter: mounts the trait but deliberately does NOT
 * override `geoJsonGeometryColumns()`, so the default empty-array shape
 * is what exercises both uncovered branches in the trait.
 */
final class FakeNoGeometryModel extends Model
{
    use HasGeoJsonGeometryColumns;

    /** @var string */
    protected $table = 'fake_no_geometry';
}

it('defaults geoJsonGeometryColumns() to an empty list', function (): void {
    // reason: the trait method is `protected static` (the trait is
    // mounted by adopters that opt-in via override), so reflection is
    // the only way to read the default value without a public override
    // that would itself bypass the line under test. PHP 8.1+ makes
    // protected members reflection-accessible without setAccessible().
    $reflection = new ReflectionMethod(FakeNoGeometryModel::class, 'geoJsonGeometryColumns');

    expect($reflection->invoke(null))->toBe([]);
});

it('skips global-scope registration when an adopter has no geometry columns', function (): void {
    // Instantiating the model forces Eloquent's lazy trait-boot, which
    // calls `bootHasGeoJsonGeometryColumns()`. With an empty column list
    // the trait must short-circuit before `addGlobalScope(...)`, so no
    // `sta.geojson-geometry` scope is registered.
    $model = new FakeNoGeometryModel;

    expect($model->getGlobalScopes())->not->toHaveKey('sta.geojson-geometry');
});
