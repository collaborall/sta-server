<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Closure;
use DateTimeImmutable;
use Exception;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use Override;

/**
 * Validates that a value is an OGC § 8.2.7 / OData EDM Edm.DateTimeOffset
 * primitive — either an ISO 8601 instant ("TimeInstant") or an ISO 8601
 * interval ("TimeInterval", `<start>/<end>` with both halves valid
 * DateTimeOffsets).
 *
 * OGC 15-078r6 § 8.2.7 defines `phenomenonTime` as a TimeInstant or
 * TimeInterval; `validTime` (out of scope for v1 storage) and `resultTime`
 * are TimeInstant only. The simple Laravel `date` rule accepts a single
 * instant but not the `/`-separated interval form, so we centralise the
 * shape check here. Both halves of an interval are required to be valid
 * ISO 8601 — clients that supply `2024-01-01/` get a STA-422.
 */
final class Iso8601TimeOrInterval implements ValidationRule
{
    /**
     * @param Closure(string): PotentiallyTranslatedString $fail
     */
    #[Override]
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            $fail("{$attribute} must be an ISO 8601 instant or interval.");

            return;
        }

        if (str_contains($value, '/')) {
            $parts = explode('/', $value, 3);
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                $fail("{$attribute} must be an ISO 8601 interval of the form <start>/<end>.");

                return;
            }

            if (! $this->parses($parts[0]) || ! $this->parses($parts[1])) {
                $fail("{$attribute} must contain two valid ISO 8601 instants separated by '/'.");
            }

            return;
        }

        if (! $this->parses($value)) {
            $fail("{$attribute} must be a valid ISO 8601 instant.");
        }
    }

    private function parses(string $value): bool
    {
        try {
            new DateTimeImmutable($value);

            return true;
        } catch (Exception) {
            return false;
        }
    }
}
