<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Http\Requests\Concerns\GuardsAgainstDeepInsert;

/**
 * Validates request bodies for `PATCH /v1.1/Things(id)` (partial update).
 *
 * OGC 15-078r6 § 9.3.4 — PATCH applies the supplied properties to the
 * existing entity, leaving omitted properties unchanged. All fields are
 * therefore optional but, when present, must satisfy the same shape rules
 * as on create.
 *
 * As on create, deep insert is rejected (STA-400) and `Locations` may be
 * supplied as an array of `{"@iot.id": N}` link-by-reference objects; the
 * controller syncs the pivot to that set.
 */
final class UpdateThingRequest extends StaFormRequest
{
    use GuardsAgainstDeepInsert;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'properties' => ['sometimes', 'nullable', 'array'],
            // RQ3 §1.1
            'type' => ['sometimes', 'string', 'in:device,connector,other'],
            'controllingConnectorId' => ['sometimes', 'nullable', 'integer'],
            // OGC § 8.2 navigation link-by-reference — sync the pivot to
            // this exact set of existing Locations.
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
