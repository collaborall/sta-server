<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Override;

/**
 * Validates request bodies for `PATCH /v1.1/ObservedProperties(id)` (partial
 * update).
 *
 * OGC 15-078r6 § 9.3.4 — only supplied properties are touched. Each
 * still-permissible field carries `sometimes` so omission is non-fatal but
 * malformed values are rejected with STA-422. `description` follows the
 * STA-006 stricter pattern (`['sometimes', 'required', 'string']`): it is
 * mandatory per OGC § 8.2.6, so when the caller explicitly supplies it the
 * value must be a non-empty string. `definition` is a URI — see
 * {@see StoreObservedPropertyRequest}.
 */
final class UpdateObservedPropertyRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'definition' => ['sometimes', 'required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9+.\-]*:/', 'max:2048'],
            'description' => ['sometimes', 'required', 'string'],
            'properties' => ['sometimes', 'nullable', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    #[Override]
    public function messages(): array
    {
        return [
            'definition.regex' => 'definition must be a valid URI.',
        ];
    }
}
