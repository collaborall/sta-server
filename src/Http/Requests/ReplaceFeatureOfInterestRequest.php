<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Illuminate\Validation\Rule;
use Override;

/**
 * Validates request bodies for `PUT /v1.1/FeaturesOfInterest(id)` (full
 * replacement).
 *
 * OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Required fields must be
 * present exactly as on create; optional fields reset to null / empty Map
 * when omitted.
 */
final class ReplaceFeatureOfInterestRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'encodingType' => ['required', 'string'],
            'feature' => ['required', 'array', new GeoJsonCrsIs4326],
            // reason: lock the geometry type to the RFC 7946 / OGC enum so
            // user-controlled strings cannot reach the
            // `ST_GeomFromGeoJSON(<PDO-quoted>)` path (docs/adr/0007).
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
            'feature.type.in' => 'feature.type must be one of: Point, MultiPoint, LineString, MultiLineString, Polygon, MultiPolygon, GeometryCollection.',
        ];
    }
}
