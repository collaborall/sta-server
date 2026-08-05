<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Http\Requests\Concerns\GuardsAgainstDeepInsert;

/**
 * Validates request bodies for `PUT /v1.1/Things(id)` (full replacement).
 *
 * OGC 15-078r6 § 9.3.5 — PUT replaces the entity's representation, so the
 * required fields must be present exactly as on create. Optional fields
 * default back to null / empty object when omitted.
 *
 * Deep insert is rejected (STA-400); `Locations` may be supplied as an array
 * of `{"@iot.id": N}` link-by-reference objects, and PUT syncs the pivot to
 * that exact set (an omitted key clears the links, matching PUT semantics).
 */
final class ReplaceThingRequest extends StaFormRequest
{
    use GuardsAgainstDeepInsert;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'properties' => ['nullable', 'array'],
            // RQ3 §1.1
            'type' => ['sometimes', 'string', 'in:device,connector,other'],
            'controllingConnectorId' => ['sometimes', 'nullable', 'integer'],
            // OGC § 8.2 navigation link-by-reference.
            'Locations' => ['sometimes', 'array'],
            'Locations.*' => [new IotIdReference('Location', 'locations')],
        ];
    }

    /**
     * @return list<string>
     */
    protected function deepInsertNavigationKeys(): array
    {
        return [
            'Datastreams',
            'Locations',
            'HistoricalLocations',
            'Configurations',
            'DeviceSecrets',
            'TaskingCapabilities',
        ];
    }

    /**
     * @return list<string>
     */
    protected function linkByReferenceKeys(): array
    {
        return ['Locations'];
    }
}
