<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Illuminate\Validation\Rule;
use Override;

/**
 * Validates request bodies for `POST /v1.1/Locations`.
 *
 * OGC 15-078r6 § 8.2.2 — `name`, `encodingType` and `location` are required;
 * `description` and `properties` are optional. `encodingType` accepts any
 * non-empty media type — § 8.2.2 lists `application/geo+json` (and
 * informatively `application/vnd.geo+json`) as examples, not a closed enum
 * (confirmed in Geonovum testbed discussion #10). The GeoJSON *geometry* is
 * still structurally validated below regardless of the declared encoding.
 *
 * The structural GeoJSON validity check runs here so misshaped payloads
 * never reach the PostGisGeometry cast — the cast performs a final SRID
 * guard but is not the entry point for shape validation.
 */
final class StoreLocationRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // reason: OGC 15-078r6 § 8.2.2 marks `description` as Mandatory.
            // The reference server 400s on missing-description payloads; we follow the spec
            // and require it on POST/PUT. PATCH (UpdateLocationRequest) keeps
            // `sometimes` so partial updates can omit it.
            'description' => ['required', 'string'],
            'encodingType' => ['required', 'string'],
            'location' => ['required', 'array', new GeoJsonCrsIs4326],
            // reason: lock the geometry type to the RFC 7946 / OGC `GeoJsonGeometry`
            // enum (docs/openapi.yaml § GeoJsonGeometry) so a client-controlled
            // free-form string cannot reach the `ST_GeomFromGeoJSON(<PDO-quoted>)`
            // path documented in docs/adr/0007-postgis-geojson-cast.md. This is the
            // pattern FeatureOfInterest (STA-009) inherits verbatim.
            'location.type' => ['required', Rule::in([
                'Point',
                'MultiPoint',
                'LineString',
                'MultiLineString',
                'Polygon',
                'MultiPolygon',
                'GeometryCollection',
            ])],
            'location.coordinates' => ['required_unless:location.type,GeometryCollection', 'array'],
            'properties' => ['nullable', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function messages(): array
    {
        return [
            'location.array' => 'location must be a GeoJSON object.',
            'location.type.required' => 'location.type is required (e.g. Point, Polygon, MultiPolygon).',
            'location.type.in' => 'location.type must be one of: Point, MultiPoint, LineString, MultiLineString, Polygon, MultiPolygon, GeometryCollection.',
            'location.coordinates.required_unless' => 'location.coordinates is required for the supplied geometry type.',
        ];
    }
}
