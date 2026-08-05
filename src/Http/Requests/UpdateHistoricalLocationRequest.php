<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

/**
 * Validates request bodies for `PATCH /v1.1/HistoricalLocations(id)`
 * (partial update).
 *
 * OGC 15-078r6 § 9.3.4 — only supplied properties are touched. `time` is
 * OGC-Mandatory so the STA-006/007 stricter pattern applies (`sometimes`
 * + `required`): omission is fine, but if the key is supplied it must carry
 * a valid datetime.
 */
final class UpdateHistoricalLocationRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'time' => ['sometimes', 'required', 'date'],
            'Thing' => ['sometimes', new IotIdReference('Thing', 'things')],
            'Locations' => ['sometimes', 'array'],
            'Locations.*' => [new IotIdReference('Locations', 'locations')],
        ];
    }
}
