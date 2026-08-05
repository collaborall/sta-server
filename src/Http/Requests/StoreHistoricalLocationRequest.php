<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

/**
 * Validates request bodies for `POST /v1.1/HistoricalLocations`.
 *
 * OGC 15-078r6 § 8.2.3 — `time` is required (ISO 8601 datetime). The
 * `Thing` reference is required (inline `{"@iot.id": N}` per § 8.2.1) and
 * must point at an existing Thing; `Locations` is an optional array of
 * inline references that, if provided, must each exist.
 *
 * Direct creation is spec-defined but rare — the dominant write path is the
 * auto-trigger fired by `HistoricalLocationRecorder` on Thing↔Location
 * mutation (docs/adr/0009).
 */
final class StoreHistoricalLocationRequest extends StaFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'time' => ['required', 'date'],
            'Thing' => ['required', new IotIdReference('Thing', 'things')],
            'Locations' => ['sometimes', 'array'],
            'Locations.*' => [new IotIdReference('Locations', 'locations')],
        ];
    }
}
