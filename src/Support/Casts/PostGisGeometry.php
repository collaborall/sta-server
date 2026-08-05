<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Support\Casts;

use Collaborall\TestbedSensordataServer\Exceptions\ValidationException as StaValidationException;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use JsonException;

/**
 * Eloquent cast for PostGIS `geometry(Geometry, 4326)` columns.
 *
 * OGC 15-078r6 § 8.2.2 (Location.location) and § 8.2.8
 * (FeatureOfInterest.feature) define the geometry attribute as a GeoJSON
 * object in the JSON wire format, but the underlying PostgreSQL column is a
 * PostGIS `geometry` (binary EWKB). Eloquent does not natively round-trip
 * the two; this cast bridges the gap.
 *
 * Round-trip behaviour, documented in `docs/adr/0007-postgis-geojson-cast.md`
 * and `docs/adr/0014-geometry-cast-query-rewrite.md`:
 *
 *  - get(): models that adopt `HasGeoJsonGeometryColumns` (Support\Concerns) push the
 *    `ST_AsGeoJSON(...)` conversion into the original SELECT, so the raw
 *    `$value` is already a GeoJSON string and the cast just decodes it.
 *    Models that do not adopt the trait still work — the cast falls back
 *    to issuing `SELECT ST_AsGeoJSON(?::geometry)` against the model's
 *    connection. Empty / null geometries become PHP `null`.
 *  - set(): the inbound `$value` is either a GeoJSON associative array
 *    (FormRequest decoded the JSON body) or a JSON string (programmatic
 *    callers). The cast validates the SRID — if a `crs` field is present
 *    with a value other than EPSG:4326, an STA-422 envelope is raised — and
 *    returns a `Query\Expression` of the form `ST_GeomFromGeoJSON('{...}')`.
 *    The JSON literal is escaped via the active PDO connection's `quote()`
 *    so the expression cannot be subverted by user content even though the
 *    binding pipeline is bypassed (only numeric coordinates and fixed-set
 *    GeoJSON type strings reach this layer; the FormRequest rejects
 *    free-form text before the cast runs).
 *
 * SRID 4326 (WGS 84) is hardcoded throughout — RULES.md R3.4 and the
 * `geometry(Geometry, 4326)` column definition both forbid any other SRID.
 *
 * @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|string|null>
 */
final class PostGisGeometry implements CastsAttributes
{
    /**
     * @param Model $model
     * @param array<string, mixed> $attributes
     * @return array<string, mixed>|null
     */
    public function get($model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_array($value)) {
            /** @var array<string, mixed> $value */
            return $value;
        }

        if (! is_string($value)) {
            return null;
        }

        // reason: ADR-0014 — models with HasGeoJsonGeometryColumns push the
        // PostGIS→GeoJSON conversion into the original SELECT, so $value
        // arrives as a JSON document we just decode. We detect that shape
        // by the leading `{`; PostGIS hex-EWKB always starts with a hex
        // digit (and the empty-geometry sentinel is `0101000020...`), so a
        // `{` is unambiguous.
        $geoJson = $value[0] === '{'
            ? $value
            : $this->fetchGeoJsonFromDatabase($model, $value);

        if (! is_string($geoJson) || $geoJson === '') {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($geoJson, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return $this->normaliseCoordinates($decoded);
    }

    /**
     * Fallback path for models that have not adopted
     * `HasGeoJsonGeometryColumns` (Support\Concerns) — ask Postgres to decode the
     * hex-EWKB to GeoJSON on demand. Kept so model factories, console
     * seeders, and tests that hydrate models without the global scope
     * (e.g. the cast unit tests) still see the canonical GeoJSON shape.
     */
    private function fetchGeoJsonFromDatabase(Model $model, string $value): ?string
    {
        $connection = $model->getConnection();
        $row = $connection->selectOne(
            'SELECT ST_AsGeoJSON(?::geometry) AS geo',
            [$value],
        );

        if ($row === null) {
            return null;
        }

        /** @var object{geo?: string|null} $row */
        $geo = $row->geo ?? null;

        return is_string($geo) ? $geo : null;
    }

    /**
     * Cast every numeric leaf inside `coordinates` to float.
     *
     * reason: ST_AsGeoJSON emits whole-number coordinates as JSON integers
     * (`5`, not `5.0`), so a round-tripped Polygon whose corners are integer
     * lat/lon values comes back type-shifted versus the client's input. The
     * OGC SensorThings spec and RFC 7946 both treat coordinate values as
     * numbers without distinguishing integer from float, but consumers
     * (the reference server included) expect floats on the wire. Normalising here keeps
     * the JSON shape stable across the PostGIS round-trip and is the only
     * place that has both the column context and the decoded value.
     *
     * @param array<string, mixed> $geo
     * @return array<string, mixed>
     */
    private function normaliseCoordinates(array $geo): array
    {
        if (array_key_exists('coordinates', $geo)) {
            $coords = $geo['coordinates'];
            $geo['coordinates'] = $this->floatify($coords);
        }

        return $geo;
    }

    private function floatify(mixed $value): mixed
    {
        if (is_int($value)) {
            return (float) $value;
        }

        if (is_array($value)) {
            $out = [];
            /** @var mixed $item */
            foreach ($value as $key => $item) {
                $out[$key] = $this->floatify($item);
            }

            return $out;
        }

        return $value;
    }

    /**
     * @param Model $model
     * @param array<string, mixed> $attributes
     */
    public function set($model, string $key, mixed $value, array $attributes): mixed
    {
        if ($value === null) {
            return null;
        }

        $geoJson = $this->decodeToArray($value, $key);

        $this->assertCompatibleSrid($geoJson, $key);

        try {
            $encoded = json_encode(
                $geoJson,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $e) {
            throw StaValidationException::forField($key, 'Geometry could not be re-encoded as GeoJSON.', previous: $e);
        }

        // reason: ST_GeomFromGeoJSON cannot accept a parameter binding when
        // the surrounding expression is interpolated into the INSERT/UPDATE
        // column list (Eloquent's `parameter()` returns the Expression
        // literal verbatim, with no binding slot). We quote the JSON via the
        // active PDO connection to neutralise any embedded single quotes —
        // GeoJSON property values can theoretically carry strings even
        // though our writes only encode `type` and `coordinates`. ADR-0007
        // captures the trade-off and the rejected alternatives.
        $pdo = DB::connection($model->getConnectionName())->getPdo();
        $quoted = $pdo->quote($encoded);

        return new Expression('ST_GeomFromGeoJSON('.$quoted.')');
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeToArray(mixed $value, string $key): array
    {
        if (is_array($value)) {
            /** @var array<string, mixed> $value */
            return $value;
        }

        if (! is_string($value)) {
            throw StaValidationException::forField(
                $key,
                'Geometry must be a GeoJSON object or its JSON string representation.',
            );
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($value, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw StaValidationException::forField($key, 'Geometry payload is not valid JSON.', previous: $e);
        }

        if (! is_array($decoded)) {
            throw StaValidationException::forField($key, 'Geometry payload must decode to a GeoJSON object.');
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Reject explicit non-4326 CRS declarations.
     *
     * GeoJSON RFC 7946 § 4 deprecates the `crs` member and pins the default
     * CRS to WGS 84 (EPSG:4326). The OGC SensorThings API inherits that
     * pinning. We reject `crs` only when it advertises an SRID other than
     * 4326 — payloads without a `crs` member are valid and assumed 4326.
     *
     * @param array<string, mixed> $geoJson
     */
    private function assertCompatibleSrid(array $geoJson, string $key): void
    {
        if (! array_key_exists('crs', $geoJson)) {
            return;
        }

        $crs = $geoJson['crs'];

        if (! is_array($crs)) {
            throw StaValidationException::forField($key, "Geometry 'crs' must be an object when present.");
        }

        $properties = $crs['properties'] ?? null;

        if (! is_array($properties)) {
            return;
        }

        $name = $properties['name'] ?? null;

        if (! is_string($name) || $name === '') {
            return;
        }

        // Accept common spellings of WGS 84. Anything else is rejected so
        // the OGC pinning stays unambiguous on the wire.
        $normalised = strtoupper($name);
        $acceptable = [
            'EPSG:4326',
            'URN:OGC:DEF:CRS:EPSG::4326',
            'URN:OGC:DEF:CRS:OGC:1.3:CRS84',
            'HTTP://WWW.OPENGIS.NET/DEF/CRS/EPSG/0/4326',
        ];

        if (! in_array($normalised, $acceptable, true)) {
            throw StaValidationException::forField(
                $key,
                "Geometry 'crs' must reference EPSG:4326 (WGS 84); got '{$name}'.",
            );
        }
    }
}
