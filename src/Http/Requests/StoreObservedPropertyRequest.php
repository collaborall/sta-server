<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Override;

/**
 * Validates request bodies for `POST /v1.1/ObservedProperties`.
 *
 * OGC 15-078r6 § 8.2.6 — `name`, `definition` and `description` are required.
 * `definition` is a **URI** pointing at a controlled-vocabulary entry (e.g. a
 * QUDT URL or a `urn:` identifier). We validate that it carries a URI scheme
 * (RFC 3986) but do not restrict the scheme to http/https — URN-style
 * identifiers are valid URIs and are accepted (Geonovum testbed discussion
 * #10). Vocabulary resolution (does the URI resolve?) is out of v1 scope.
 * `properties` is the optional free-form Map.
 */
final class StoreObservedPropertyRequest extends StaFormRequest
{
    /**
     * Absolute-URI check: an RFC 3986 scheme followed by a colon. Accepts
     * `http(s)://…`, `urn:…`, `ftp://…`; rejects scheme-less strings.
     */
    private const string URI_PATTERN = 'regex:/^[A-Za-z][A-Za-z0-9+.\-]*:/';

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'definition' => ['required', 'string', self::URI_PATTERN, 'max:2048'],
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
