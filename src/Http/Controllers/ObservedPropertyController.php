<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;
use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\ConflictException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Requests\ReplaceObservedPropertyRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\StoreObservedPropertyRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\UpdateObservedPropertyRequest;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservedPropertyCollection;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservedPropertyResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP entry point for the `ObservedProperties` entity set.
 *
 * Implements OGC 15-078r6 § 8.2.6 (ObservedProperty entity) and § 9.3
 * (CRUD semantics). ObservedProperty is a standalone entity with no inbound
 * FKs of its own; Datastream (STA-005) carries the FK in the other direction.
 *
 * Only `$top` / `$skip` paging is honoured; the remaining OData query
 * options land in STA-010.
 */
final readonly class ObservedPropertyController
{
    use HandlesODataQuery;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->resolvePaging($request);

        $base = ObservedProperty::query();
        $this->applyODataQuery($base, $request, ObservedProperty::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'id');

        /** @var Collection<int, ObservedProperty> $observedProperties */
        $observedProperties = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('ObservedProperties', $this->mergeODataIntoPaging($request, [
                '$top' => $top,
                '$skip' => $skip + $top,
            ]))
            : null;

        $collection = new ObservedPropertyCollection(
            $observedProperties,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = ObservedProperty::query()->whereKey($id);
        $this->applyODataQuery($query, $request, ObservedProperty::class);

        $observedProperty = $query->first();
        if ($observedProperty === null) {
            throw NotFoundException::forEntity('ObservedProperties', $id);
        }

        $resource = new ObservedPropertyResource($observedProperty);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    /**
     * OGC 15-078r6 § 8.2.4 — `Datastreams({id})/ObservedProperty` singleton
     * navigation. The DatastreamResource advertises this link, so the route
     * must resolve the related ObservedProperty rather than 405/404.
     */
    public function forDatastream(Request $request, int $datastreamId): JsonResponse
    {
        /** @var Datastream|null $datastream */
        $datastream = Datastream::query()->find($datastreamId);

        if ($datastream === null) {
            throw NotFoundException::forEntity('Datastreams', $datastreamId);
        }

        $observedProperty = $this->findOrFail((int) $datastream->observed_property_id);

        return $this->json(new ObservedPropertyResource($observedProperty)->toArray($request), 200);
    }

    public function store(StoreObservedPropertyRequest $request): JsonResponse
    {
        /** @var array{name: string, definition: string, description: string, properties?: array<string, mixed>|null} $data */
        $data = $request->validated();

        $observedProperty = ObservedProperty::query()->create($this->mapToColumns($data));

        $payload = new ObservedPropertyResource($observedProperty)->toArray($request);
        $id = $observedProperty->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('ObservedProperties', $id),
        ]);
    }

    public function update(UpdateObservedPropertyRequest $request, int $id): JsonResponse
    {
        $observedProperty = $this->findOrFail($id);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        if ($data !== []) {
            $observedProperty->fill($this->mapToColumns($data))->save();
        }

        return $this->json(new ObservedPropertyResource($observedProperty->refresh())->toArray($request), 200);
    }

    public function replace(ReplaceObservedPropertyRequest $request, int $id): JsonResponse
    {
        $observedProperty = $this->findOrFail($id);

        /** @var array{name: string, definition: string, description: string, properties?: array<string, mixed>|null} $data */
        $data = $request->validated();

        // OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Reset nullable
        // fields the caller omitted so the stored state matches the body.
        $observedProperty->fill([
            'name' => $data['name'],
            'definition' => $data['definition'],
            'description' => $data['description'],
            'properties' => $data['properties'] ?? null,
        ])->save();

        return $this->json(new ObservedPropertyResource($observedProperty->refresh())->toArray($request), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $observedProperty = $this->findOrFail($id);

        // reason: STA-005 introduced `datastreams.observed_property_id` FK
        // with `ON DELETE RESTRICT` (OGC § 8.2.4 — Datastreams cannot be
        // orphaned). Pre-checking surfaces an STA-409 envelope; same
        // pattern as ThingController and SensorController.
        $dependent = (int) Datastream::query()->where('observed_property_id', $id)->count();
        if ($dependent > 0) {
            throw ConflictException::forForeignKey(
                'ObservedProperties',
                $id,
                'Cannot delete ObservedProperties('.$id.') because '.$dependent.' dependent Datastream(s) reference it.',
            );
        }

        $observedProperty->delete();

        return $this->json([
            '@iot.id' => $id,
        ], 200);
    }

    /**
     * Translate the OGC PascalCase request shape into the snake_case Eloquent
     * column names. Only keys actually present in `$data` are forwarded —
     * PATCH semantics demand we leave omitted columns untouched. The OGC
     * field names map 1:1 to columns here (no PascalCase↔snake split exists
     * on ObservedProperty), but the helper is kept consistent with the rest
     * of the package so future field additions slot in without rewriting the
     * controller flow.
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
        if (array_key_exists('definition', $data)) {
            $columns['definition'] = $data['definition'];
        }
        if (array_key_exists('description', $data)) {
            $columns['description'] = $data['description'];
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
     * Resolve an ObservedProperty by primary key or throw STA-404.
     *
     * reason: STA-017 — see ThingController::findOrFail. DB faults bubble
     * to the 500 path; only the genuine missing-PK case becomes 404.
     */
    private function findOrFail(int $id): ObservedProperty
    {
        /** @var ObservedProperty|null $observedProperty */
        $observedProperty = ObservedProperty::query()->find($id);

        if ($observedProperty === null) {
            throw NotFoundException::forEntity('ObservedProperties', $id);
        }

        return $observedProperty;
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
