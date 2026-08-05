<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * Serialises a TaskingCapability into the RQ3 JSON shape — see
 * references/RQ3-SPEC.md §1.7.
 *
 * Reproduces the wire format previously emitted by
 * {@see ShapesRq3Entities::shapeTaskingCapability()},
 * but routes the `Thing` singleton and `Tasks` collection navigation
 * properties through {@see EmitsExpandedRelations}.
 *
 * @property-read TaskingCapability $resource
 */
final class TaskingCapabilityResource extends JsonResource
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var TaskingCapability $cap */
        $cap = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = (int) $cap->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('TaskingCapabilities', $id),
            'name' => $cap->name,
            'description' => $cap->description,
            'thingId' => $cap->thing_id,
            'taskingParameters' => $cap->tasking_parameters ?? new stdClass,
            'properties' => $cap->properties ?? new stdClass,
        ];

        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'Thing',
            fn (): string => $links->navigationLink('TaskingCapabilities', $id, 'Thing'),
            fn (): ?array => $this->inlineSingleton($request, $cap, 'thing', ThingResource::class),
        );
        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Tasks',
            fn (): string => $links->navigationLink('TaskingCapabilities', $id, 'Tasks'),
            fn (): array => $this->inlineHasMany($request, $cap, 'tasks', TaskResource::class),
        );

        return $this->withSelection($payload);
    }
}
