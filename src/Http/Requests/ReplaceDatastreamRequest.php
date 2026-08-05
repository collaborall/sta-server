<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Http\Requests\Concerns\NormalisesUnitOfMeasurement;
use Illuminate\Validation\Rule;
use Override;

/**
 * Validates request bodies for `PUT /v1.1/Datastreams(id)` (full replacement).
 *
 * OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Required fields must be
 * present exactly as on create; optional fields reset to null / empty Map
 * when omitted.
 */
final class ReplaceDatastreamRequest extends StaFormRequest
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
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],

            // OGC 18-088 Table 10 — the object is mandatory but its three
            // keys MAY be null (SHALL be null for a unitless Datastream).
            // Missing keys are normalised to null before validation.
            'unitOfMeasurement' => ['present', 'array'],
            'unitOfMeasurement.name' => ['nullable', 'string'],
            'unitOfMeasurement.symbol' => ['nullable', 'string'],
            'unitOfMeasurement.definition' => ['nullable', 'string'],

            'observationType' => ['required', 'string'],

            'observedArea' => ['nullable', 'array', new GeoJsonCrsIs4326],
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

            'properties' => ['nullable', 'array'],

            'Thing' => ['required', new IotIdReference('Thing', 'things')],
            'Sensor' => ['required', new IotIdReference('Sensor', 'sensors')],
            'ObservedProperty' => ['required', new IotIdReference('ObservedProperty', 'observed_properties')],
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
