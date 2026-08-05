<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

/**
 * Marker interface for entities exposing geometry columns to spatial
 * `$filter` geo-functions (`geo.intersects`, `st_within`, `st_intersects`,
 * `geo.distance`).
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.5 (Geospatial functions). Only
 * entities with a PostGIS geometry column (`Locations.location`,
 * `FeaturesOfInterest.feature`) implement this. A geo-function whose first
 * argument names a property absent from {@see self::odataGeometryProperties()}
 * is rejected with STA-400 — the same allowlist discipline the scalar
 * `$filter` property map enforces.
 *
 * Like {@see OdataFilterableEntity::odataProperties()}, the map's VALUES are
 * hard-coded column names baked into the entity source and never carry user
 * input. This is the load-bearing invariant that keeps the geometry column
 * name out of any interpolated SQL — the visitor only ever interpolates a
 * column string it read from this map, and binds the WKT/EWKT value and
 * numeric distance as PDO parameters.
 */
interface OdataSpatiallyFilterableEntity
{
    /**
     * @return array<string, string> Map of `odata-property-name => geometry-column-name`.
     */
    public static function odataGeometryProperties(): array;
}
