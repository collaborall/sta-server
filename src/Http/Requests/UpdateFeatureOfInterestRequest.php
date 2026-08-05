<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Illuminate\Validation\Rule;
use Override;

/**
 * Validates request bodies for `PATCH /v1.1/FeaturesOfInterest(id)`
 * (partial update).
 *
 * OGC 15-078r6 § 9.3.4 — only supplied properties are touched. Each
 * still-permissible field carries `sometimes` so omission is non-fatal but
 * malformed values are rejected with STA-422.
 *
 * `description` follows the STA-006/007 stricter pattern (`sometimes`,
 * `required`, `string`) — OGC § 8.2.8 marks it Mandatory; a PATCH cannot
 * legally blank it.
 */
final class UpdateFeatureOfInterestRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'required', 'string'],
            'encodingType' => ['sometimes', 'required', 'string'],
            'feature' => ['sometimes', 'required', 'array', new GeoJsonCrsIs4326],
            // reason: lock the geometry type to the RFC 7946 / OGC enum so
            // user-controlled strings cannot reach the
            // `ST_GeomFromGeoJSON(<PDO-quoted>)` path (docs/adr/0007).
            'feature.type' => ['required_with:feature', Rule::in([
                'Point',
                'MultiPoint',
                'LineString',
                'MultiLineString',
                'Polygon',
                'MultiPolygon',
                'GeometryCollection',
            ])],
            'feature.coordinates' => ['required_with:feature', 'array'],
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
            'feature.type.in' => 'feature.type must be one of: Point, MultiPoint, LineString, MultiLineString, Polygon, MultiPolygon, GeometryCollection.',
        ];
    }
}
