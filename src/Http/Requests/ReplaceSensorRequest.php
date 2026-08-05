<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Http\Requests\Rules\StringOrJsonObject;

/**
 * Validates request bodies for `PUT /v1.1/Sensors(id)` (full replacement).
 *
 * OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Required fields must be
 * present exactly as on create; optional fields reset to null / empty Map
 * when omitted. `encodingType` is unconstrained and `metadata` accepts a
 * string or a JSON object — see {@see StoreSensorRequest}.
 */
final class ReplaceSensorRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'encodingType' => ['required', 'string'],
            'metadata' => ['required', new StringOrJsonObject],
            'properties' => ['nullable', 'array'],
        ];
    }
}
