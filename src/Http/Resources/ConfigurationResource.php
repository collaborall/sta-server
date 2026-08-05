<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\Configuration;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * Serialises a Configuration into the RQ3 JSON shape — see
 * references/RQ3-SPEC.md §1.5.
 *
 * Reproduces the wire format previously emitted by
 * {@see ShapesRq3Entities::shapeConfiguration()},
 * but routes the `DeviceModel` and `Thing` singleton navigation properties
 * through {@see EmitsExpandedRelations}. `Thing@iot.navigationLink` is only
 * surfaced when the row carries a `thing_id` (templates have none); when the
 * client expands `Thing` on a template the inlined value is literal `null`.
 *
 * @property-read Configuration $resource
 */
final class ConfigurationResource extends JsonResource
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var Configuration $config */
        $config = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = (int) $config->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('Configurations', $id),
            'status' => $config->status,
            'validFrom' => $config->valid_from->toIso8601ZuluString(),
            'thingId' => $config->thing_id,
            'deviceModelId' => $config->device_model_id,
            'payload' => $config->payload ?? new stdClass,
            'schemaSnapshot' => $config->schema_snapshot ?? new stdClass,
        ];

        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'DeviceModel',
            fn (): string => $links->navigationLink('Configurations', $id, 'DeviceModel'),
            fn (): ?array => $this->inlineSingleton($request, $config, 'deviceModel', DeviceModelResource::class),
        );

        // reason: SPEC §1.5 — templates carry `thing_id = NULL` and omit the
        // Thing navigation entirely. Only surface the relation (link or
        // inlined payload) when the row is attached to a Thing, mirroring the
        // legacy ShapesRq3Entities::shapeConfiguration() shape.
        if ($config->thing_id !== null) {
            $payload = $this->emitSingletonNavigationOrExpanded(
                $payload,
                'Thing',
                fn (): string => $links->navigationLink('Configurations', $id, 'Thing'),
                fn (): ?array => $this->inlineSingleton($request, $config, 'thing', ThingResource::class),
            );
        }

        return $this->withSelection($payload);
    }
}
