<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Http\Requests\Concerns\GuardsAgainstDeepInsert;
use Collaborall\TestbedSensordataServer\Http\Requests\Concerns\NormalisesUnitOfMeasurement;
use Illuminate\Validation\Rule;
use Override;

/**
 * Validates request bodies for `POST /v1.1/Datastreams`.
 *
 * OGC 15-078r6 § 8.2.4 — `name`, `description`, `unitOfMeasurement`,
 * `observationType`, `Thing`, `Sensor` and `ObservedProperty` are required.
 * `observedArea` and `properties` are optional.
 *
 * `unitOfMeasurement` is a mandatory JSON Map with three keys: `name`,
 * `symbol`, `definition`. Per OGC 18-088 Table 10 the values MAY be null —
 * indeed they SHALL be null for a Datastream without a unit (e.g. an
 * `OM_TruthObservation`). Only the value *shape* is validated (nullable
 * string); the object itself must be present but may be empty. Missing keys
 * are normalised to null before validation (see
 * {@see NormalisesUnitOfMeasurement}) so the stored/emitted Map always carries
 * the full three-key shape (matches the reference server).
 *
 * `observationType` accepts any non-empty string. The OM value list in
 * § 8.2.4 is non-exclusive and the field is dropped in STA 2.0; the
 * reference server does not enforce it (Geonovum testbed discussion #10), so
 * neither do we. `ObservationTypes` still provides the well-known constants.
 *
 * The three FK references use the OGC inline `<EntitySet>@iot.id` shape
 * (§ 8.2 navigation reference) validated via the STA-004-introduced
 * `IotIdReference` rule against `pgsql_sta`.
 *
 * `observedArea` accepts a client-supplied GeoJSON polygon for v1 — the
 * auto-derivation from the Datastream's Locations is deferred. The same
 * GeoJSON structural rules as Location.location are applied.
 */
final class StoreDatastreamRequest extends StaFormRequest
{
    use GuardsAgainstDeepInsert {
        prepareForValidation as protected guardAgainstDeepInsert;
    }
    use NormalisesUnitOfMeasurement;

    #[Override]
    protected function prepareForValidation(): void
    {
        $this->guardAgainstDeepInsert();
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

    /**
     * Only `Observations` is a to-many navigation that a client might try to
     * deep-insert; `Thing`/`Sensor`/`ObservedProperty` are link-by-reference
     * `@iot.id` objects validated by {@see IotIdReference} and must not be
     * guarded here.
     *
     * @return list<string>
     */
    protected function deepInsertNavigationKeys(): array
    {
        return ['Observations'];
    }
}
