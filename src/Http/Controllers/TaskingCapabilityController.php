<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\Task;
use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Exceptions\ValidationException as StaValidationException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\ShapesRq3Entities;
use Collaborall\TestbedSensordataServer\Http\Resources\TaskingCapabilityResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException as LaravelValidationException;

/**
 * RQ3 TaskingCapability controller — see references/RQ3-SPEC.md §1.7 / §1.8.
 *
 * `thing_id` must point at a Thing with `type='connector'`; the rule is
 * enforced application-side and surfaced as STA-422 to keep clients on the
 * happy path.
 */
final readonly class TaskingCapabilityController
{
    use HandlesODataQuery;
    use ShapesRq3Entities;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->paging($request);
        $query = TaskingCapability::query();
        $this->applyODataQuery($query, $request, TaskingCapability::class);

        $total = (int) (clone $query)->count();
        $query = $this->applyDefaultOrderBy($query, $request, 'id');

        /** @var Collection<int, TaskingCapability> $rows */
        $rows = $query->skip($skip)->take($top)->get();

        $expanded = $this->expandedRelations($request);
        $selected = $this->selectedProperties($request);
        $items = $rows->map(function (TaskingCapability $c) use ($request, $expanded, $selected): array {
            $resource = new TaskingCapabilityResource($c);
            $resource->expanded($expanded)->selected($selected);

            return $resource->toArray($request);
        })->all();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('TaskingCapabilities', $this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        return $this->json($this->envelopeCollection($items, $total, $nextLink), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = TaskingCapability::query()->whereKey($id);
        $this->applyODataQuery($query, $request, TaskingCapability::class);

        $cap = $query->first();
        if ($cap === null) {
            throw NotFoundException::forEntity('TaskingCapabilities', $id);
        }

        $resource = new TaskingCapabilityResource($cap);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request, required: true);
        $this->assertThingIsConnector($this->intFromValidated($data['thingId']));

        $cap = TaskingCapability::query()->create($this->mapColumns($data));

        return $this->json(
            $this->shapeTaskingCapability($this->links, $cap),
            201,
            ['Location' => $this->links->selfLink('TaskingCapabilities', (int) $cap->id)],
        );
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $cap = $this->findOrFail($id);
        $data = $this->validatePayload($request, required: false);

        if (isset($data['thingId'])) {
            $this->assertThingIsConnector($this->intFromValidated($data['thingId']));
        }
        if ($data !== []) {
            $cap->fill($this->mapColumns($data))->save();
        }

        return $this->json($this->shapeTaskingCapability($this->links, $cap->refresh()), 200);
    }

    public function replace(Request $request, int $id): JsonResponse
    {
        $cap = $this->findOrFail($id);
        $data = $this->validatePayload($request, required: true);
        $this->assertThingIsConnector($this->intFromValidated($data['thingId']));

        $cap->fill([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'thing_id' => $data['thingId'],
            'tasking_parameters' => $data['taskingParameters'] ?? [],
            'properties' => $data['properties'] ?? [],
        ])->save();

        return $this->json($this->shapeTaskingCapability($this->links, $cap->refresh()), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $cap = $this->findOrFail($id);
        $cap->delete();

        return $this->json(['@iot.id' => $id], 200);
    }

    /**
     * `Things({id})/TaskingCapabilities` nested collection. Only meaningful
     * for `type='connector'` Things — for others we still return an empty
     * collection rather than a 404 so a uniform client can probe.
     */
    public function capabilitiesForThing(Request $request, int $thingId): JsonResponse
    {
        if (Thing::query()->whereKey($thingId)->doesntExist()) {
            throw NotFoundException::forEntity('Things', $thingId);
        }

        [$top, $skip] = $this->paging($request);
        $query = TaskingCapability::query()->where('thing_id', $thingId)->orderBy('id');
        $total = (int) (clone $query)->count();

        /** @var Collection<int, TaskingCapability> $rows */
        $rows = $query->skip($skip)->take($top)->get();
        $items = $rows->map(fn (TaskingCapability $c): array => $this->shapeTaskingCapability($this->links, $c))->all();

        return $this->json($this->envelopeCollection($items, $total, null), 200);
    }

    /**
     * RQ3 §1.8 — `Tasks({id})/TaskingCapability` singleton navigation. The
     * TaskResource advertises this link, so it must resolve the parent
     * TaskingCapability rather than 405.
     */
    public function forTask(Request $request, int $taskId): JsonResponse
    {
        /** @var Task|null $task */
        $task = Task::query()->find($taskId);

        if ($task === null) {
            throw NotFoundException::forEntity('Tasks', $taskId);
        }

        $cap = TaskingCapability::query()->find((int) $task->tasking_capability_id);
        if ($cap === null) {
            throw NotFoundException::forEntity('TaskingCapabilities', (int) $task->tasking_capability_id);
        }

        $resource = new TaskingCapabilityResource($cap);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $required): array
    {
        $rules = [
            'name' => [$required ? 'required' : 'sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'thingId' => [$required ? 'required' : 'sometimes', 'integer'],
            'taskingParameters' => ['sometimes', 'nullable', 'array'],
            'properties' => ['sometimes', 'nullable', 'array'],
        ];

        try {
            /** @var array<string, mixed> $validated */
            $validated = Validator::make($request->all(), $rules)->validate();

            return $validated;
        } catch (LaravelValidationException $e) {
            throw StaValidationException::fromLaravel($e);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function mapColumns(array $data): array
    {
        $columns = [];
        if (array_key_exists('name', $data)) {
            $columns['name'] = $data['name'];
        }
        if (array_key_exists('description', $data)) {
            $columns['description'] = $data['description'];
        }
        if (array_key_exists('thingId', $data)) {
            $columns['thing_id'] = $data['thingId'];
        }
        if (array_key_exists('taskingParameters', $data)) {
            $columns['tasking_parameters'] = $data['taskingParameters'];
        }
        if (array_key_exists('properties', $data)) {
            $columns['properties'] = $data['properties'];
        }

        return $columns;
    }

    private function assertThingIsConnector(int $thingId): void
    {
        /** @var Thing|null $thing */
        $thing = Thing::query()->find($thingId);
        if ($thing === null) {
            throw StaValidationException::forField('thingId', 'Referenced Thing does not exist.');
        }
        if ($thing->type !== 'connector') {
            throw StaValidationException::forField(
                'thingId',
                "TaskingCapability.thing_id must reference a Thing with type='connector' (got '{$thing->type}').",
            );
        }
    }

    private function findOrFail(int $id): TaskingCapability
    {
        /** @var TaskingCapability|null $cap */
        $cap = TaskingCapability::query()->find($id);
        if ($cap === null) {
            throw NotFoundException::forEntity('TaskingCapabilities', $id);
        }

        return $cap;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function paging(Request $request): array
    {
        $defaultTop = $this->intFromValidated($this->config->get('sensorthings.pagination.default_top', 100));
        $maxTop = $this->intFromValidated($this->config->get('sensorthings.pagination.max_top', 10_000));
        $top = (int) $request->query('$top', (string) $defaultTop);
        $skip = (int) $request->query('$skip', '0');
        $top = $top > 0 ? min($top, $maxTop) : $defaultTop;
        $skip = max(0, $skip);

        return [$top, $skip];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $extraHeaders
     */
    private function json(array $payload, int $status, array $extraHeaders = []): JsonResponse
    {
        $headers = ['Content-Type' => 'application/json;charset=UTF-8'] + $extraHeaders;

        return new JsonResponse(
            data: $payload,
            status: $status,
            headers: $headers,
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
