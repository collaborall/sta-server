<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\Task;
use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Exceptions\ValidationException as StaValidationException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\ShapesRq3Entities;
use Collaborall\TestbedSensordataServer\Http\Resources\TaskResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\Tasking\TaskMqttPublisher;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException as LaravelValidationException;

/**
 * RQ3 Task controller — see references/RQ3-SPEC.md §1.7 / §1.8 / §2.
 *
 * MQTT publish contract: every transition into `status='pending'` triggers
 * exactly one publish on `{topic_prefix}/Tasks/{taskingCapabilityId}`. We
 * fire from `store()` (when the caller posts with `status=pending`) and
 * from `update()` / `replace()` (when the PATCH/PUT moves the row from
 * any non-pending status into `pending`).
 */
final readonly class TaskController
{
    use HandlesODataQuery;
    use ShapesRq3Entities;

    /** @var list<string> */
    private const array STATUSES = ['created', 'pending', 'running', 'completed', 'failed'];

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
        private TaskMqttPublisher $publisher,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->paging($request);
        $query = Task::query();
        $this->applyODataQuery($query, $request, Task::class);

        $total = (int) (clone $query)->count();
        $query = $this->applyDefaultOrderBy($query, $request, 'id');

        /** @var Collection<int, Task> $rows */
        $rows = $query->skip($skip)->take($top)->get();

        $expanded = $this->expandedRelations($request);
        $selected = $this->selectedProperties($request);
        $items = $rows->map(function (Task $t) use ($request, $expanded, $selected): array {
            $resource = new TaskResource($t);
            $resource->expanded($expanded)->selected($selected);

            return $resource->toArray($request);
        })->all();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('Tasks', $this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        return $this->json($this->envelopeCollection($items, $total, $nextLink), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = Task::query()->whereKey($id);
        $this->applyODataQuery($query, $request, Task::class);

        $task = $query->first();
        if ($task === null) {
            throw NotFoundException::forEntity('Tasks', $id);
        }

        $resource = new TaskResource($task);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request, required: true);
        $this->assertCapabilityExists($this->intFromValidated($data['taskingCapabilityId']));

        $task = Task::query()->create([
            'tasking_capability_id' => $data['taskingCapabilityId'],
            'creation_time' => $data['creationTime'] ?? CarbonImmutable::now(),
            'tasking_parameters' => $data['taskingParameters'],
            'status' => $data['status'] ?? 'created',
            'result' => $data['result'] ?? null,
            'started_at' => $data['startedAt'] ?? null,
            'completed_at' => $data['completedAt'] ?? null,
        ]);

        if ($task->status === 'pending') {
            $this->publisher->publish($task);
        }

        return $this->json(
            $this->shapeTask($this->links, $task),
            201,
            ['Location' => $this->links->selfLink('Tasks', (int) $task->id)],
        );
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $task = $this->findOrFail($id);
        $previousStatus = $task->status;
        $data = $this->validatePayload($request, required: false);

        if (isset($data['taskingCapabilityId'])) {
            $this->assertCapabilityExists($this->intFromValidated($data['taskingCapabilityId']));
        }
        if ($data !== []) {
            $task->fill($this->mapColumns($data))->save();
        }

        if ($previousStatus !== 'pending' && $task->status === 'pending') {
            $this->publisher->publish($task);
        }

        return $this->json($this->shapeTask($this->links, $task->refresh()), 200);
    }

    public function replace(Request $request, int $id): JsonResponse
    {
        $task = $this->findOrFail($id);
        $previousStatus = $task->status;
        $data = $this->validatePayload($request, required: true);
        $this->assertCapabilityExists($this->intFromValidated($data['taskingCapabilityId']));

        $task->fill([
            'tasking_capability_id' => $data['taskingCapabilityId'],
            'creation_time' => $data['creationTime'] ?? $task->creation_time,
            'tasking_parameters' => $data['taskingParameters'],
            'status' => $data['status'] ?? 'created',
            'result' => $data['result'] ?? null,
            'started_at' => $data['startedAt'] ?? null,
            'completed_at' => $data['completedAt'] ?? null,
        ])->save();

        if ($previousStatus !== 'pending' && $task->status === 'pending') {
            $this->publisher->publish($task);
        }

        return $this->json($this->shapeTask($this->links, $task->refresh()), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $task = $this->findOrFail($id);
        $task->delete();

        return $this->json(['@iot.id' => $id], 200);
    }

    /**
     * `TaskingCapabilities({id})/Tasks` nested collection.
     */
    public function tasksForCapability(Request $request, int $capabilityId): JsonResponse
    {
        if (TaskingCapability::query()->whereKey($capabilityId)->doesntExist()) {
            throw NotFoundException::forEntity('TaskingCapabilities', $capabilityId);
        }

        [$top, $skip] = $this->paging($request);
        $query = Task::query()->where('tasking_capability_id', $capabilityId)->orderBy('id');
        $total = (int) (clone $query)->count();

        /** @var Collection<int, Task> $rows */
        $rows = $query->skip($skip)->take($top)->get();
        $items = $rows->map(fn (Task $t): array => $this->shapeTask($this->links, $t))->all();

        return $this->json($this->envelopeCollection($items, $total, null), 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $required): array
    {
        $rules = [
            'taskingCapabilityId' => [$required ? 'required' : 'sometimes', 'integer'],
            'creationTime' => ['sometimes', 'nullable', 'date'],
            'taskingParameters' => [$required ? 'required' : 'sometimes', 'array'],
            'status' => ['sometimes', 'string', 'in:'.implode(',', self::STATUSES)],
            'result' => ['sometimes', 'nullable', 'array'],
            'startedAt' => ['sometimes', 'nullable', 'date'],
            'completedAt' => ['sometimes', 'nullable', 'date'],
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
        if (array_key_exists('taskingCapabilityId', $data)) {
            $columns['tasking_capability_id'] = $data['taskingCapabilityId'];
        }
        if (array_key_exists('creationTime', $data)) {
            $columns['creation_time'] = $data['creationTime'];
        }
        if (array_key_exists('taskingParameters', $data)) {
            $columns['tasking_parameters'] = $data['taskingParameters'];
        }
        if (array_key_exists('status', $data)) {
            $columns['status'] = $data['status'];
        }
        if (array_key_exists('result', $data)) {
            $columns['result'] = $data['result'];
        }
        if (array_key_exists('startedAt', $data)) {
            $columns['started_at'] = $data['startedAt'];
        }
        if (array_key_exists('completedAt', $data)) {
            $columns['completed_at'] = $data['completedAt'];
        }

        return $columns;
    }

    private function assertCapabilityExists(int $id): void
    {
        if (TaskingCapability::query()->whereKey($id)->doesntExist()) {
            throw StaValidationException::forField('taskingCapabilityId', 'Referenced TaskingCapability does not exist.');
        }
    }

    private function findOrFail(int $id): Task
    {
        /** @var Task|null $task */
        $task = Task::query()->find($id);
        if ($task === null) {
            throw NotFoundException::forEntity('Tasks', $id);
        }

        return $task;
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
