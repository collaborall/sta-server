<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Override;

/**
 * Validates request bodies for `POST /v1.1/Observations`.
 *
 * OGC 15-078r6 § 8.2.7 — `phenomenonTime`, `result` and `Datastream` are
 * required. `resultTime`, `resultQuality`, `parameters` are optional.
 * `FeatureOfInterest` is optional too — when absent, the server auto-
 * resolves it from the Datastream's Thing's current Location per
 * OGC § 10.2.1 (ADR-0012); when supplied it must reference an existing
 * FeatureOfInterest row.
 *
 * `result` is free-form per OMS (number, string, vector, complex Map).
 * The only validation on it is presence; the controller forwards the value
 * to the database as raw JSON without coercion.
 *
 * `resultQuality` and `parameters` are OGC Maps — validated as arrays at
 * this layer; the JsonObject cast preserves their Map shape downstream.
 *
 * The two FK references use the OGC inline `<EntitySet>@iot.id` shape
 * validated via the STA-004-introduced `IotIdReference` rule.
 */
final class StoreObservationRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phenomenonTime' => ['required', new Iso8601TimeOrInterval],
            'resultTime' => ['nullable', new Iso8601TimeOrInterval],

            // reason: OGC § 8.2.7 — `result` is free-form per OMS. We require
            // presence but not type; the controller stores the value as raw
            // JSON. `present` admits null/false/0/"" payloads that strict
            // `required` would reject — Observations can legitimately carry
            // boolean and zero-valued numeric results.
            'result' => ['present'],

            'resultQuality' => ['nullable', 'array'],
            'parameters' => ['nullable', 'array'],

            'Datastream' => ['required', new IotIdReference('Datastream', 'datastreams')],
            'FeatureOfInterest' => ['nullable', new IotIdReference('FeatureOfInterest', 'features_of_interest')],
        ];
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function messages(): array
    {
        return [
            'result.present' => 'result is required.',
        ];
    }
}
