<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Override;

/**
 * Validates request bodies for `POST /v1.1/Datastreams({id})/Observations`.
 *
 * OGC 15-078r6 § 9.2.6 — creating an Observation through the Datastream's
 * navigation link. The body shape is identical to {@see StoreObservationRequest}
 * (keep the two in sync) with one difference: the parent Datastream is taken
 * from the URL, so a body `Datastream` link is *optional* here. When present
 * it must still reference an existing row (the `IotIdReference` rule) and the
 * controller rejects a link whose id conflicts with the URL id.
 */
final class StoreObservationForDatastreamRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'phenomenonTime' => ['required', new Iso8601TimeOrInterval],
            'resultTime' => ['nullable', new Iso8601TimeOrInterval],

            // reason: OGC § 8.2.7 — `result` is free-form per OMS; see
            // StoreObservationRequest for why `present` (not `required`).
            'result' => ['present'],

            'resultQuality' => ['nullable', 'array'],
            'parameters' => ['nullable', 'array'],

            // Parent comes from the URL — the body link is optional, unlike the
            // top-level POST /v1.1/Observations where it is required.
            'Datastream' => ['nullable', new IotIdReference('Datastream', 'datastreams')],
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
