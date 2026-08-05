<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Illuminate\Validation\Rule;
use Override;

/**
 * Validates request bodies for `PATCH /v1.1/Locations(id)` (partial update).
 *
 * OGC 15-078r6 § 9.3.4 — only supplied properties are touched. Each
 * still-permissible field carries `sometimes` so omission is non-fatal but
 * malformed values are rejected with STA-422.
 */
final class UpdateLocationRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'encodingType' => ['sometimes', 'required', 'string'],
            'location' => ['sometimes', 'required', 'array', new GeoJsonCrsIs4326],
            // reason: lock the geometry type to the RFC 7946 / OGC enum so
            // user-controlled strings cannot reach the
            // `ST_GeomFromGeoJSON(<PDO-quoted>)` path (docs/adr/0007).
            'location.type' => ['required_with:location', Rule::in([
                'Point',
                'MultiPoint',
                'LineString',
                'MultiLineString',
                'Polygon',
                'MultiPolygon',
                'GeometryCollection',
            ])],
            'location.coordinates' => ['required_with:location', 'array'],
            'properties' => ['sometimes', 'nullable', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function messages(): array
    {
        return [
            'location.type.in' => 'location.type must be one of: Point, MultiPoint, LineString, MultiLineString, Polygon, MultiPolygon, GeometryCollection.',
        ];
    }
}
