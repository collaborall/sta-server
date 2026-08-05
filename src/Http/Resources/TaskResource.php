<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\Task;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * Serialises a Task into the RQ3 JSON shape — see references/RQ3-SPEC.md §1.7.
 *
 * Reproduces the wire format previously emitted by
 * {@see ShapesRq3Entities::shapeTask()},
 * but routes the `TaskingCapability` singleton navigation through
 * {@see EmitsExpandedRelations}.
 *
 * @property-read Task $resource
 */
final class TaskResource extends JsonResource
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var Task $task */
        $task = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = (int) $task->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('Tasks', $id),
            'creationTime' => $task->creation_time->toIso8601ZuluString(),
            'taskingParameters' => $task->tasking_parameters ?? new stdClass,
            'status' => $task->status,
            'result' => $task->result,
            'startedAt' => $task->started_at?->toIso8601ZuluString(),
            'completedAt' => $task->completed_at?->toIso8601ZuluString(),
            'taskingCapabilityId' => $task->tasking_capability_id,
        ];

        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'TaskingCapability',
            fn (): string => $links->navigationLink('Tasks', $id, 'TaskingCapability'),
            fn (): ?array => $this->inlineSingleton($request, $task, 'taskingCapability', TaskingCapabilityResource::class),
        );

        return $this->withSelection($payload);
    }
}
