<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Http\Requests\Rules\StringOrJsonObject;

/**
 * Validates request bodies for `PATCH /v1.1/Sensors(id)` (partial update).
 *
 * OGC 15-078r6 § 9.3.4 — only supplied properties are touched. Each
 * still-permissible field carries `sometimes` so omission is non-fatal but
 * malformed values are rejected with STA-422. `encodingType` is unconstrained
 * and `metadata` accepts a string or a JSON object — see {@see StoreSensorRequest}.
 */
final class UpdateSensorRequest extends StaFormRequest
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
            'metadata' => ['sometimes', 'required', new StringOrJsonObject],
            'properties' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
