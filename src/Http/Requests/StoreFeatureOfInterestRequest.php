<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Illuminate\Validation\Rule;
use Override;

/**
 * Validates request bodies for `POST /v1.1/FeaturesOfInterest`.
 *
 * OGC 15-078r6 § 8.2.8 — `name`, `description`, `encodingType` and
 * `feature` are required; `properties` is optional. `encodingType` accepts
 * any non-empty media type (§ 8.2.8's list is non-exclusive — see discussion
 * #10); the GeoJSON *geometry* is still structurally validated below.
 *
 * The structural GeoJSON validity check runs here so misshaped payloads
 * never reach the PostGisGeometry cast — the cast performs a final SRID
 * guard but is not the entry point for shape validation.
 */
final class StoreFeatureOfInterestRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            // reason: OGC 15-078r6 § 8.2.8 marks `description` as Mandatory.
            // PATCH (UpdateFeatureOfInterestRequest) follows STA-006/007's
            // stricter pattern (`sometimes`, `required`, `string`) so partial
            // updates cannot blank the column either.
            'description' => ['required', 'string'],
            'encodingType' => ['required', 'string'],
            'feature' => ['required', 'array', new GeoJsonCrsIs4326],
            // reason: lock the geometry type to the RFC 7946 / OGC `GeoJsonGeometry`
            // enum (docs/openapi.yaml § GeoJsonGeometry) so a client-controlled
            // free-form string cannot reach the `ST_GeomFromGeoJSON(<PDO-quoted>)`
            // path documented in docs/adr/0007-postgis-geojson-cast.md. Second
            // adopter of the STA-003 enum-lock pattern.
            'feature.type' => ['required', Rule::in([
                'Point',
                'MultiPoint',
                'LineString',
                'MultiLineString',
                'Polygon',
                'MultiPolygon',
                'GeometryCollection',
            ])],
            'feature.coordinates' => ['required_unless:feature.type,GeometryCollection', 'array'],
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
            'feature.array' => 'feature must be a GeoJSON object.',
            'feature.type.required' => 'feature.type is required (e.g. Point, Polygon, MultiPolygon).',
            'feature.type.in' => 'feature.type must be one of: Point, MultiPoint, LineString, MultiLineString, Polygon, MultiPolygon, GeometryCollection.',
            'feature.coordinates.required_unless' => 'feature.coordinates is required for the supplied geometry type.',
        ];
    }
}
