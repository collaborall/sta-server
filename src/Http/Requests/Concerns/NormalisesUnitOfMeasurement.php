<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests\Concerns;

/**
 * Normalises a Datastream `unitOfMeasurement` object into its canonical
 * three-key shape *before* validation.
 *
 * OGC 18-088 Table 10 — `unitOfMeasurement` is a mandatory JSON object of
 * three keys (`name`, `symbol`, `definition`) whose values MAY be null and
 * SHALL be null when the Datastream has no unit (e.g. an
 * `OM_TruthObservation`). Clients may send explicit nulls, an empty object,
 * or omit individual keys — the reference server accepts all of these
 * and fills in the blanks; we match it.
 *
 * Backfilling here (rather than in the controller) is deliberate: Laravel's
 * `validated()` silently drops an *empty* nested array, so an incoming
 * `"unitOfMeasurement": {}` would never reach the controller. Rewriting the
 * input to the full three-key shape before validation guarantees the key
 * survives `validated()` and the stored/emitted Map is always well-formed.
 */
trait NormalisesUnitOfMeasurement
{
    protected function normaliseUnitOfMeasurementInput(): void
    {
        if (! $this->has('unitOfMeasurement')) {
            return;
        }

        $uom = $this->input('unitOfMeasurement');
        if (! is_array($uom)) {
            // Leave a non-object value for the `array` rule to reject.
            return;
        }

        $this->merge([
            'unitOfMeasurement' => [
                'name' => $uom['name'] ?? null,
                'symbol' => $uom['symbol'] ?? null,
                'definition' => $uom['definition'] ?? null,
            ],
        ]);
    }
}
