<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Support\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;

/**
 * Push the PostGIS → GeoJSON conversion into the original SELECT so the
 * geometry cast does not have to issue an extra `SELECT ST_AsGeoJSON(?)`
 * round-trip on every attribute access.
 *
 * Models opt-in by `use HasGeoJsonGeometryColumns` and listing their
 * geometry attributes via `geoJsonGeometryColumns()`. The trait boots a
 * global scope that wraps each listed column with `ST_AsGeoJSON(...)` in
 * the query's column list. PostgreSQL emits two columns with the same
 * label (the original geometry + the JSON alias); PDO's FETCH_OBJ keeps
 * the last write, so the JSON string lands in the model's attribute bag
 * and the cast's `get()` decodes it without a second query. See ADR-0014
 * for the trade-off versus per-instance memoisation.
 */
trait HasGeoJsonGeometryColumns
{
    /**
     * Geometry-bearing column names that should be read back as GeoJSON
     * strings rather than raw EWKB. Override in the adopting model.
     *
     * @return list<string>
     */
    protected static function geoJsonGeometryColumns(): array
    {
        return [];
    }

    protected static function bootHasGeoJsonGeometryColumns(): void
    {
        $columns = static::geoJsonGeometryColumns();

        if ($columns === []) {
            return;
        }

        // reason: a Closure-based global scope captures the column list
        // at boot, side-stepping the static-call indirection that PHPStan
        // cannot follow through a Scope subclass typed on Model. The
        // scope itself has the same effect as a dedicated Scope class.
        static::addGlobalScope(
            'sta.geojson-geometry',
            static function (Builder $builder) use ($columns): void {
                $query = $builder->getQuery();
                $grammar = $query->getGrammar();
                $table = $builder->getModel()->getTable();

                // reason: a fresh Eloquent\Builder leaves the underlying
                // query's $columns null, which the grammar emits as
                // `select *`. addSelect() with a raw Expression would
                // *replace* the implicit `*` with just our expression
                // and strip every other column. Seed the explicit
                // `<table>.*` first so the wrapped JSON alias is appended
                // after it.
                if ($query->columns === null) {
                    $query->select($table.'.*');
                }

                foreach ($columns as $column) {
                    // reason: $column comes from the adopting model's
                    // own static method (not user input), but the
                    // grammar's wrap() escapes the identifier anyway as
                    // defence in depth (RULES R5.5). Aliasing back to
                    // the original name lets PDO's FETCH_OBJ overwrite
                    // the raw EWKB property with the JSON string, so
                    // the PostGisGeometry cast sees a decoded payload
                    // and skips its fallback ST_AsGeoJSON round-trip.
                    $qualified = $grammar->wrap($table.'.'.$column);
                    $alias = $grammar->wrap($column);

                    $builder->addSelect(new Expression(
                        'ST_AsGeoJSON('.$qualified.') AS '.$alias,
                    ));
                }
            },
        );
    }
}
