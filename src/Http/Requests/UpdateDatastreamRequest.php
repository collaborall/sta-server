<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Http\Requests\Concerns\NormalisesUnitOfMeasurement;
use Illuminate\Validation\Rule;
use Override;

/**
 * Validates request bodies for `PATCH /v1.1/Datastreams(id)` (partial update).
 *
 * OGC 15-078r6 § 9.3.4 — only supplied properties are touched. Each still-
 * permissible field carries `sometimes` so omission is non-fatal but
 * malformed values are rejected with STA-422 (the STA-006/007 stricter PATCH
 * pattern: `['sometimes', 'required', ...]`).
 *
 * Policy on the three FK fields:
 *
 *   OGC § 8.2.4 does not explicitly forbid changing a Datastream's parent
 *   Thing / Sensor / ObservedProperty via PATCH. We allow it but validate
 *   the same way as on POST — the inline reference must point at an
 *   existing row on `pgsql_sta`. Re-targeting a Datastream is a destructive
 *   operation against its (future) Observations and is documented as
 *   "supported but rare" in the OpenAPI spec.
 */
final class UpdateDatastreamRequest extends StaFormRequest
{
    use NormalisesUnitOfMeasurement;

    #[Override]
    protected function prepareForValidation(): void
    {
        $this->normaliseUnitOfMeasurementInput();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'required', 'string'],

            // reason: if `unitOfMeasurement` is supplied on PATCH it replaces
            // the whole Map. Per OGC 18-088 Table 10 the three keys MAY be
            // null (SHALL be null for a unitless Datastream), so only the
            // value shape is validated; omitted keys are normalised to null
            // before validation. The parent carries `sometimes` so leaving
            // unitOfMeasurement out entirely is non-fatal.
            'unitOfMeasurement' => ['sometimes', 'array'],
            'unitOfMeasurement.name' => ['nullable', 'string'],
            'unitOfMeasurement.symbol' => ['nullable', 'string'],
            'unitOfMeasurement.definition' => ['nullable', 'string'],

            'observationType' => ['sometimes', 'required', 'string'],

            'observedArea' => ['sometimes', 'nullable', 'array', new GeoJsonCrsIs4326],
            'observedArea.type' => ['required_with:observedArea', Rule::in([
                'Point',
                'MultiPoint',
                'LineString',
                'MultiLineString',
                'Polygon',
                'MultiPolygon',
                'GeometryCollection',
            ])],
            'observedArea.coordinates' => ['required_with:observedArea', 'array'],

            'properties' => ['sometimes', 'nullable', 'array'],

            'Thing' => ['sometimes', 'required', new IotIdReference('Thing', 'things')],
            'Sensor' => ['sometimes', 'required', new IotIdReference('Sensor', 'sensors')],
            'ObservedProperty' => ['sometimes', 'required', new IotIdReference('ObservedProperty', 'observed_properties')],
        ];
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function messages(): array
    {
        return [
            'observedArea.array' => 'observedArea must be a GeoJSON object.',
            'observedArea.type.in' => 'observedArea.type must be one of: Point, MultiPoint, LineString, MultiLineString, Polygon, MultiPolygon, GeometryCollection.',
            'observedArea.coordinates.required_with' => 'observedArea.coordinates is required when observedArea is supplied.',
        ];
    }
}
