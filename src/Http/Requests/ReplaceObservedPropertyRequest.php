<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Override;

/**
 * Validates request bodies for `PUT /v1.1/ObservedProperties(id)` (full
 * replacement).
 *
 * OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Required fields must be
 * present exactly as on create; optional fields reset to null / empty Map
 * when omitted. `definition` is a URI — see {@see StoreObservedPropertyRequest}.
 */
final class ReplaceObservedPropertyRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'definition' => ['required', 'string', 'regex:/^[A-Za-z][A-Za-z0-9+.\-]*:/', 'max:2048'],
            'description' => ['required', 'string'],
            'properties' => ['nullable', 'array'],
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
