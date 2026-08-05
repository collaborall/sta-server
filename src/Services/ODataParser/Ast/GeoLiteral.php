<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use Collaborall\TestbedSensordataServer\Services\ODataParser\NodeVisitor;

/**
 * A geography / geometry literal in an OData `$filter` expression.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.5 (Geospatial functions) + OData v4
 * ABNF `geographyLiteral` / `geometryLiteral`. The surface this server
 * accepts is the OData prefixed form carrying a WKT (optionally
 * SRID-qualified) body:
 *
 *   geography'SRID=4326;POINT(4.9 52.3)'
 *   geography'POINT(4.9 52.3)'
 *   geometry'POLYGON((...))'
 *
 * The lexer strips the `geography`/`geometry` prefix and the surrounding
 * quotes, so {@see self::$wkt} carries only the inner body — either a bare
 * WKT string or the `SRID=<n>;WKT` extended form. When no SRID is given the
 * visitor defaults it to 4326 (the sole SRID the geometry columns store,
 * RULES.md R3.4) before handing the value to PostGIS as a parameter binding.
 *
 * The value never touches the SQL string: the visitor passes {@see self::$ewkt}
 * as a bound `?` parameter to `ST_GeomFromEWKT(?)` / `ST_GeogFromText(?)`.
 */
final readonly class GeoLiteral extends Node
{
    /**
     * Default SRID applied when the literal omits an explicit `SRID=...;`
     * prefix. WGS 84, matching the `geometry(Geometry, 4326)` columns.
     */
    public const int DEFAULT_SRID = 4326;

    public function __construct(
        /** The inner literal body as written by the client (for error messages). */
        public string $raw,
        /** The WKT body without any `SRID=...;` prefix, e.g. `POINT(4.9 52.3)`. */
        public string $wkt,
        /** The SRID declared in the literal, or the {@see self::DEFAULT_SRID} fallback. */
        public int $srid,
    ) {}

    /**
     * The Extended WKT form PostGIS `ST_GeomFromEWKT` expects:
     * `SRID=<srid>;<wkt>`. Emitted as a single bound parameter.
     */
    public function ewkt(): string
    {
        return 'SRID='.$this->srid.';'.$this->wkt;
    }

    public function accept(NodeVisitor $visitor): mixed
    {
        return $visitor->visitGeoLiteral($this);
    }
}
