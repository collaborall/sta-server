<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Illuminate\Translation\PotentiallyTranslatedString;
use Override;

/**
 * Validates a `{ "@iot.id": <int> }` reference object against the existence of
 * the referenced row on `pgsql_sta`.
 *
 * OGC 15-078r6 § 8.2 uses inline reference objects (`{"@iot.id": N}`) to
 * point at other entities when writing — e.g. `Thing@iot.id` inside a
 * HistoricalLocation POST body. Laravel's `exists` validator uses
 * dot-notation paths, which collides with the literal `.` in `@iot.id`; this
 * rule sidesteps the dot-notation problem by walking the shape ourselves.
 *
 * The rule is configured with the entity-set name (for the error message)
 * and the target table on `pgsql_sta`.
 */
final readonly class IotIdReference implements ValidationRule
{
    public function __construct(
        private string $entitySet,
        private string $table,
    ) {}

    /**
     * @param Closure(string): PotentiallyTranslatedString $fail
     */
    #[Override]
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            $fail("{$this->entitySet}.@iot.id is required.");

            return;
        }

        $id = $value['@iot.id'] ?? null;
        if (! is_int($id) && ! (is_string($id) && ctype_digit($id))) {
            $fail("{$this->entitySet}.@iot.id is required.");

            return;
        }

        $exists = DB::connection('pgsql_sta')->table($this->table)
            ->where('id', (int) $id)
            ->exists();

        if (! $exists) {
            $fail("The supplied {$this->entitySet}.@iot.id does not exist.");
        }
    }
}
