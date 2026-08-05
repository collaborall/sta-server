<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Http\Requests\Rules\StringOrJsonObject;

/**
 * Validates request bodies for `POST /v1.1/Sensors`.
 *
 * OGC 15-078r6 § 8.2.5 — `name`, `description`, `encodingType` and `metadata`
 * are required. `properties` is the optional free-form Map. `encodingType`
 * accepts any non-empty media type: the media-type list in § 8.2.5 is a
 * non-exclusive set of examples, not a closed enum (confirmed by the
 * reference-server maintainer in Geonovum testbed discussion #10), so we do not constrain it.
 */
final class StoreSensorRequest extends StaFormRequest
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
            // reason: OGC § 8.2.5 types `metadata` by `encodingType` — a URL /
            // inline markup string for most media types, or an inline JSON
            // object for `application/json`. Accept both shapes (matches the
            // FROST reference server — discussion #10); the SensorMetadata cast
            // canonicalises an object to JSON text on write.
            'metadata' => ['required', new StringOrJsonObject],
            'properties' => ['nullable', 'array'],
        ];
    }
}
