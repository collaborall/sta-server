<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Http\Requests\Concerns\GuardsAgainstDeepInsert;

/**
 * Validates request bodies for `POST /v1.1/Things`.
 *
 * OGC 15-078r6 § 8.2.1 — `name` is required, `description` is optional,
 * `properties` is an optional free-form object.
 *
 * Deep insert (inline related entities such as `Datastreams`/
 * `HistoricalLocations`) is not supported and is rejected with STA-400 by
 * {@see GuardsAgainstDeepInsert} rather than silently stripped. The one
 * navigation accepted on write is `Locations` as an array of
 * `{"@iot.id": N}` link-by-reference objects (OGC § 8.2 navigation
 * link-by-reference); the controller attaches the pivot in a transaction.
 */
final class StoreThingRequest extends StaFormRequest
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
            // RQ3 §1.1 — optional on create; DB default is 'device'.
            'type' => ['sometimes', 'string', 'in:device,connector,other'],
            'controllingConnectorId' => ['sometimes', 'nullable', 'integer'],
            // OGC § 8.2 navigation link-by-reference — array of existing
            // Location references. Each element must exist on pgsql_sta.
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
