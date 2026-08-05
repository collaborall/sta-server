<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Accepts a value that is either a non-empty string or a JSON object/array.
 *
 * OGC 15-078r6 § 8.2.5 defines `Sensor.metadata` as a single value whose
 * concrete type follows `encodingType`: a URL/markup string for most media
 * types, or an inline JSON document (object) for `application/json`. The
 * reference server (FROST) accepts both shapes; constraining the field to a
 * bare string rejected valid object payloads with STA-422 (Geonovum testbed
 * discussion #10).
 *
 * A JSON body decoded by Laravel presents an object as an associative array
 * and a string as a string, so both PHP shapes are permitted here. Emptiness
 * is still rejected — `required` handles the absent/empty-string/empty-array
 * cases upstream, and this rule guards the remaining "present but wrong type"
 * case with a message that names both accepted shapes.
 */
final class StringOrJsonObject implements ValidationRule
{
    /**
     * @param Closure(string): PotentiallyTranslatedString $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_array($value)) {
            return;
        }

        if (is_string($value) && $value !== '') {
            return;
        }

        $fail("The {$attribute} field must be a string or a JSON object.");
    }
}
