<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\OpenApi\OpenApiSchemaContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * Serialises a Thing into the OGC SensorThings JSON shape.
 *
 * Implements OGC 15-078r6 § 8.2.1 — a Thing carries `name`, `description`,
 * `properties`, the `@iot.id` / `@iot.selfLink` control information, and
 * navigation links to `Datastreams`, `HistoricalLocations`, `Locations`.
 *
 * Per ADR-0013 (STA-010b) any navigation property the client expanded via
 * `$expand=` is emitted inline as a full child collection envelope under
 * the navigation property name, replacing the `<Rel>@iot.navigationLink`
 * entry. Resources opt-in via {@see EmitsExpandedRelations}.
 *
 * @property-read Thing $resource
 */
final class ThingResource extends JsonResource implements OpenApiSchemaContract
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    public static function openApiSchemaName(): string
    {
        return 'Thing';
    }

    /**
     * OGC 15-078r6 § 8.2.1 response shape — matches the unconditional emission
     * in {@see self::toArray()}.
     *
     * @return array<string, mixed>
     */
    public static function openApiSchema(): array
    {
        return [
            'type' => 'object',
            'required' => [
                '@iot.id',
                '@iot.selfLink',
                'name',
                'description',
                'properties',
                'Datastreams@iot.navigationLink',
                'HistoricalLocations@iot.navigationLink',
                'Locations@iot.navigationLink',
            ],
            'properties' => [
                '@iot.id' => ['type' => 'integer'],
                '@iot.selfLink' => ['type' => 'string', 'format' => 'uri'],
                'name' => ['type' => 'string', 'maxLength' => 255],
                'description' => ['type' => 'string', 'nullable' => true],
                'properties' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                    'nullable' => true,
                ],
                'Datastreams@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
                'HistoricalLocations@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
                'Locations@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var Thing $thing */
        $thing = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = $thing->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('Things', $id),
            'name' => $thing->name,
            'description' => $thing->description,
            'properties' => $thing->properties ?? new stdClass,
            // RQ3 §1.1 — type taxonomy + optional self-FK to the controlling
            // connector Thing. `type` is always present (DB default 'device');
            // `controllingConnectorId` may be null.
            'type' => $thing->type,
            'controllingConnectorId' => $thing->controlling_connector_id,
        ];

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Configurations',
            fn (): string => $links->navigationLink('Things', $id, 'Configurations'),
            fn (): array => $this->inlineHasMany($request, $thing, 'configurations', ConfigurationResource::class),
        );
        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'DeviceSecrets',
            fn (): string => $links->navigationLink('Things', $id, 'DeviceSecrets'),
            fn (): array => $this->inlineHasMany($request, $thing, 'deviceSecrets', DeviceSecretResource::class),
        );
        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'TaskingCapabilities',
            fn (): string => $links->navigationLink('Things', $id, 'TaskingCapabilities'),
            fn (): array => $this->inlineHasMany($request, $thing, 'taskingCapabilities', TaskingCapabilityResource::class),
        );
        if ($thing->type === 'connector') {
            $payload = $this->emitNavigationOrExpanded(
                $payload,
                'ControlledDevices',
                fn (): string => $links->navigationLink('Things', $id, 'ControlledDevices'),
                fn (): array => $this->inlineHasMany($request, $thing, 'controlledDevices', self::class),
            );
        }
        if ($thing->controlling_connector_id !== null) {
            $payload = $this->emitSingletonNavigationOrExpanded(
                $payload,
                'ControllingConnector',
                fn (): string => $links->navigationLink('Things', $id, 'ControllingConnector'),
                fn (): ?array => $this->inlineSingleton($request, $thing, 'controllingConnector', self::class),
            );
        }

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Datastreams',
            fn (): string => $links->navigationLink('Things', $id, 'Datastreams'),
            fn (): array => $this->inlineHasMany($request, $thing, 'datastreams', DatastreamResource::class),
        );
        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'HistoricalLocations',
            fn (): string => $links->navigationLink('Things', $id, 'HistoricalLocations'),
            fn (): array => $this->inlineHasMany($request, $thing, 'historicalLocations', HistoricalLocationResource::class),
        );

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Locations',
            fn (): string => $links->navigationLink('Things', $id, 'Locations'),
            fn (): array => $this->inlineBelongsToMany($request, $thing, 'locations', LocationResource::class),
        );

        return $this->withSelection($payload);
    }
}
