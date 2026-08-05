<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Override;

/**
 * Validates request bodies for `PUT /v1.1/Observations(id)` (full replacement).
 *
 * OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Required fields must be
 * present exactly as on create; optional fields reset to null when omitted.
 * FoI auto-resolution still applies when `FeatureOfInterest` is omitted.
 */
final class ReplaceObservationRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phenomenonTime' => ['required', new Iso8601TimeOrInterval],
            'resultTime' => ['nullable', new Iso8601TimeOrInterval],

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
