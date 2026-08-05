<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

/**
 * Validates request bodies for `PUT /v1.1/HistoricalLocations(id)` (full
 * replacement).
 *
 * OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Required fields must be
 * present exactly as on create.
 */
final class ReplaceHistoricalLocationRequest extends StaFormRequest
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
