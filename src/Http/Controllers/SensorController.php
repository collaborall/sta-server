<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\ConflictException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Requests\ReplaceSensorRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\StoreSensorRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\UpdateSensorRequest;
use Collaborall\TestbedSensordataServer\Http\Resources\SensorCollection;
use Collaborall\TestbedSensordataServer\Http\Resources\SensorResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP entry point for the `Sensors` entity set.
 *
 * Implements OGC 15-078r6 § 8.2.5 (Sensor entity) and § 9.3 (CRUD semantics).
 * Sensor is a standalone entity with no inbound FKs of its own; Datastream
 * (STA-005) carries the FK in the other direction.
 *
 * Only `$top` / `$skip` paging is honoured; the remaining OData query
 * options land in STA-010.
 */
final readonly class SensorController
{
    use HandlesODataQuery;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->resolvePaging($request);

        $base = Sensor::query();
        $this->applyODataQuery($base, $request, Sensor::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'id');

        /** @var Collection<int, Sensor> $sensors */
        $sensors = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('Sensors', $this->mergeODataIntoPaging($request, [
                '$top' => $top,
                '$skip' => $skip + $top,
            ]))
            : null;

        $collection = new SensorCollection(
            $sensors,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = Sensor::query()->whereKey($id);
        $this->applyODataQuery($query, $request, Sensor::class);

        $sensor = $query->first();
        if ($sensor === null) {
            throw NotFoundException::forEntity('Sensors', $id);
        }

        $resource = new SensorResource($sensor);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    /**
     * OGC 15-078r6 § 8.2.4 — `Datastreams({id})/Sensor` singleton navigation.
     * The DatastreamResource advertises this link, so the route must resolve
     * the related Sensor rather than 405/404.
     */
    public function forDatastream(Request $request, int $datastreamId): JsonResponse
    {
        /** @var Datastream|null $datastream */
        $datastream = Datastream::query()->find($datastreamId);

        if ($datastream === null) {
            throw NotFoundException::forEntity('Datastreams', $datastreamId);
        }

        $sensor = $this->findOrFail((int) $datastream->sensor_id);

        return $this->json(new SensorResource($sensor)->toArray($request), 200);
    }

    public function store(StoreSensorRequest $request): JsonResponse
    {
        /** @var array{name: string, description: string, encodingType: string, metadata: string|array<string, mixed>, properties?: array<string, mixed>|null} $data */
        $data = $request->validated();

        $sensor = Sensor::query()->create($this->mapToColumns($data));

        $payload = new SensorResource($sensor)->toArray($request);
        $id = $sensor->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('Sensors', $id),
        ]);
    }

    public function update(UpdateSensorRequest $request, int $id): JsonResponse
    {
        $sensor = $this->findOrFail($id);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        if ($data !== []) {
            $sensor->fill($this->mapToColumns($data))->save();
        }

        return $this->json(new SensorResource($sensor->refresh())->toArray($request), 200);
    }

    public function replace(ReplaceSensorRequest $request, int $id): JsonResponse
    {
        $sensor = $this->findOrFail($id);

        /** @var array{name: string, description: string, encodingType: string, metadata: string|array<string, mixed>, properties?: array<string, mixed>|null} $data */
        $data = $request->validated();

        // OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Reset nullable
        // fields the caller omitted so the stored state matches the body.
        $sensor->fill([
            'name' => $data['name'],
            'description' => $data['description'],
            'encoding_type' => $data['encodingType'],
            'metadata' => $data['metadata'],
            'properties' => $data['properties'] ?? null,
        ])->save();

        return $this->json(new SensorResource($sensor->refresh())->toArray($request), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $sensor = $this->findOrFail($id);

        // reason: STA-005 introduced `datastreams.sensor_id` FK with
        // `ON DELETE RESTRICT` (OGC § 8.2.4 — Datastreams cannot be
        // orphaned). Pre-checking surfaces an STA-409 envelope; same
        // pattern as ThingController and ObservedPropertyController.
        $dependent = (int) Datastream::query()->where('sensor_id', $id)->count();
        if ($dependent > 0) {
            throw ConflictException::forForeignKey(
                'Sensors',
                $id,
                'Cannot delete Sensors('.$id.') because '.$dependent.' dependent Datastream(s) reference it.',
            );
        }

        $sensor->delete();

        return $this->json([
            '@iot.id' => $id,
        ], 200);
    }

    /**
     * Translate the OGC PascalCase request shape into the snake_case
     * Eloquent column names. Only keys actually present in `$data` are
     * forwarded — PATCH semantics demand we leave omitted columns untouched.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function mapToColumns(array $data): array
    {
        $columns = [];

        if (array_key_exists('name', $data)) {
            $columns['name'] = $data['name'];
        }
        if (array_key_exists('description', $data)) {
            $columns['description'] = $data['description'];
        }
        if (array_key_exists('encodingType', $data)) {
            $columns['encoding_type'] = $data['encodingType'];
        }
        if (array_key_exists('metadata', $data)) {
            $columns['metadata'] = $data['metadata'];
        }
        if (array_key_exists('properties', $data)) {
            $columns['properties'] = $data['properties'];
        }

        return $columns;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function resolvePaging(Request $request): array
    {
        $defaultTopValue = $this->config->get('sensorthings.pagination.default_top', 100);
        $maxTopValue = $this->config->get('sensorthings.pagination.max_top', 10_000);

        $defaultTop = is_int($defaultTopValue) ? $defaultTopValue : 100;
        $maxTop = is_int($maxTopValue) ? $maxTopValue : 10_000;

        $top = $this->positiveInt($request->query('$top'), $defaultTop, '$top');
        if ($top > $maxTop) {
            $top = $maxTop;
        }
        $skip = $this->positiveInt($request->query('$skip'), 0, '$skip', allowZero: true);

        return [$top, $skip];
    }

    private function positiveInt(mixed $raw, int $default, string $option, bool $allowZero = false): int
    {
        if ($raw === null || $raw === '') {
            return $default;
        }

        if (! is_string($raw) && ! is_int($raw)) {
            throw BadRequestException::invalidQuery(
                "Query option '{$option}' must be a non-negative integer.",
                target: $option,
            );
        }

        $value = (string) $raw;
        if (! ctype_digit($value)) {
            throw BadRequestException::invalidQuery(
                "Query option '{$option}' must be a non-negative integer.",
                target: $option,
            );
        }

        $int = (int) $value;
        if ($int === 0 && ! $allowZero) {
            throw BadRequestException::invalidQuery(
                "Query option '{$option}' must be greater than zero.",
                target: $option,
            );
        }

        return $int;
    }

    /**
     * Resolve a Sensor by primary key or throw STA-404.
     *
     * reason: STA-017 — see ThingController::findOrFail. DB faults bubble
     * to the 500 path; only the genuine missing-PK case becomes 404.
     */
    private function findOrFail(int $id): Sensor
    {
        /** @var Sensor|null $sensor */
        $sensor = Sensor::query()->find($id);

        if ($sensor === null) {
            throw NotFoundException::forEntity('Sensors', $id);
        }

        return $sensor;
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
