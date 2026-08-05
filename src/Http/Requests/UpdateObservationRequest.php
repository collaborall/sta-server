<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

/**
 * Validates request bodies for `PATCH /v1.1/Observations(id)` (partial update).
 *
 * OGC 15-078r6 § 9.3.4 — only supplied properties are touched. Each
 * permissible field carries `sometimes` so omission is non-fatal but
 * malformed values are rejected with STA-422 (same stricter-PATCH pattern
 * as the other entities).
 *
 * Re-targeting an Observation's Datastream or FeatureOfInterest via PATCH
 * is allowed (the spec does not forbid it) but the inline reference must
 * point at an existing row.
 */
final class UpdateObservationRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phenomenonTime' => ['sometimes', 'required', new Iso8601TimeOrInterval],
            'resultTime' => ['sometimes', 'nullable', new Iso8601TimeOrInterval],

            'result' => ['sometimes', 'present'],

            'resultQuality' => ['sometimes', 'nullable', 'array'],
            'parameters' => ['sometimes', 'nullable', 'array'],

            'Datastream' => ['sometimes', 'required', new IotIdReference('Datastream', 'datastreams')],
            'FeatureOfInterest' => ['sometimes', 'required', new IotIdReference('FeatureOfInterest', 'features_of_interest')],
        ];
    }
}
