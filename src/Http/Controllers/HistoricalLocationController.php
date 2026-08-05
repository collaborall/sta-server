<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Requests\ReplaceHistoricalLocationRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\StoreHistoricalLocationRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\UpdateHistoricalLocationRequest;
use Collaborall\TestbedSensordataServer\Http\Resources\HistoricalLocationCollection;
use Collaborall\TestbedSensordataServer\Http\Resources\HistoricalLocationResource;
use Collaborall\TestbedSensordataServer\Services\HistoricalLocationRecorder;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP entry point for the `HistoricalLocations` entity set.
 *
 * Implements OGC 15-078r6 § 8.2.3 (HistoricalLocation entity), § 8.2.1.1
 * (Thing↔Location relationship — backs `Things({id})/HistoricalLocations`
 * and `Locations({id})/HistoricalLocations`) and § 9.3 (CRUD semantics).
 *
 * Direct write paths go through `HistoricalLocationRecorder` so the same
 * idempotency rule that protects the auto-trigger (docs/adr/0009) also
 * protects manual POSTs.
 *
 * Only `$top` / `$skip` paging is honoured; the remaining OData query
 * options land in STA-010.
 */
final readonly class HistoricalLocationController
{
    use HandlesODataQuery;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
        private HistoricalLocationRecorder $recorder,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->resolvePaging($request);

        $base = HistoricalLocation::query();
        $this->applyODataQuery($base, $request, HistoricalLocation::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'id');

        /** @var Collection<int, HistoricalLocation> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('HistoricalLocations', $this->mergeODataIntoPaging($request, [
                '$top' => $top,
                '$skip' => $skip + $top,
            ]))
            : null;

        $collection = new HistoricalLocationCollection(
            $rows,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = HistoricalLocation::query()->whereKey($id);
        $this->applyODataQuery($query, $request, HistoricalLocation::class);

        $row = $query->first();
        if ($row === null) {
            throw NotFoundException::forEntity('HistoricalLocations', $id);
        }

        $resource = new HistoricalLocationResource($row);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(StoreHistoricalLocationRequest $request): JsonResponse
    {
        /** @var array{time: string, Thing: array{'@iot.id': int}, Locations?: list<array{'@iot.id': int}>} $data */
        $data = $request->validated();

        $thing = $this->findThingOrFail($data['Thing']['@iot.id']);
        $locationIds = $this->extractLocationIds($data['Locations'] ?? null);
        $time = CarbonImmutable::parse($data['time']);

        $snapshot = $this->recorder->record($thing, $locationIds, $time);

        $payload = new HistoricalLocationResource($snapshot)->toArray($request);
        $id = $snapshot->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('HistoricalLocations', $id),
        ]);
    }

    public function update(UpdateHistoricalLocationRequest $request, int $id): JsonResponse
    {
        $row = $this->findOrFail($id);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        if (array_key_exists('time', $data) && is_string($data['time'])) {
            $row->time = CarbonImmutable::parse($data['time']);
        }
        if (isset($data['Thing']) && is_array($data['Thing']) && isset($data['Thing']['@iot.id'])) {
            /** @var int $thingId */
            $thingId = $data['Thing']['@iot.id'];
            $row->thing_id = $thingId;
        }
        $row->save();

        if (isset($data['Locations']) && is_array($data['Locations'])) {
            /** @var list<array{'@iot.id': int}> $locations */
            $locations = $data['Locations'];
            $row->locations()->sync($this->extractLocationIds($locations) ?? []);
        }

        return $this->json(new HistoricalLocationResource($row->refresh())->toArray($request), 200);
    }

    public function replace(ReplaceHistoricalLocationRequest $request, int $id): JsonResponse
    {
        $row = $this->findOrFail($id);

        /** @var array{time: string, Thing: array{'@iot.id': int}, Locations?: list<array{'@iot.id': int}>} $data */
        $data = $request->validated();

        // OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Reset all fields
        // and the Locations pivot so the stored state matches the body.
        $row->thing_id = $data['Thing']['@iot.id'];
        $row->time = CarbonImmutable::parse($data['time']);
        $row->save();

        $row->locations()->sync($this->extractLocationIds($data['Locations'] ?? null) ?? []);

        return $this->json(new HistoricalLocationResource($row->refresh())->toArray($request), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $row = $this->findOrFail($id);
        $row->delete();

        return $this->json([
            '@iot.id' => $id,
        ], 200);
    }

    /**
     * Nested-path action — `GET /v1.1/Things({id})/HistoricalLocations`.
     *
     * OGC 15-078r6 § 9.2.4 + § 8.2.3 — returns the HistoricalLocations
     * associated with the given Thing. A missing parent Thing returns
     * STA-404.
     */
    public function forThing(Request $request, int $thingId): JsonResponse
    {
        $thing = $this->findThingOrFail($thingId);

        [$top, $skip] = $this->resolvePaging($request);

        $base = $thing->historicalLocations()->getQuery();
        $this->applyODataQuery($base, $request, HistoricalLocation::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'historical_locations.id');

        /** @var Collection<int, HistoricalLocation> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->navigationLink('Things', $thing->id, 'HistoricalLocations').'?'.
                http_build_query($this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        $collection = new HistoricalLocationCollection(
            $rows,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    /**
     * Nested-path action — `GET /v1.1/Locations({id})/HistoricalLocations`.
     *
     * OGC 15-078r6 § 9.2.4 + § 8.2.3 — returns the HistoricalLocations that
     * include the given Location in their snapshot pivot. A missing parent
     * Location returns STA-404.
     */
    public function forLocation(Request $request, int $locationId): JsonResponse
    {
        $location = $this->findLocationOrFail($locationId);

        [$top, $skip] = $this->resolvePaging($request);

        /** @var BelongsToMany<HistoricalLocation, Location> $relation */
        $relation = $location->historicalLocations();
        $base = $relation->getQuery();
        $this->applyODataQuery($base, $request, HistoricalLocation::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'historical_locations.id');

        /** @var Collection<int, HistoricalLocation> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->navigationLink('Locations', $location->id, 'HistoricalLocations').'?'.
                http_build_query($this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        $collection = new HistoricalLocationCollection(
            $rows,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    /**
     * @param list<array{'@iot.id': int}>|null $locations
     * @return list<int>|null
     */
    private function extractLocationIds(?array $locations): ?array
    {
        if ($locations === null) {
            return null;
        }

        $ids = [];
        foreach ($locations as $entry) {
            $ids[] = (int) $entry['@iot.id'];
        }

        return $ids;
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
     * Resolve a HistoricalLocation by primary key or throw STA-404.
     *
     * reason: STA-017 — see ThingController::findOrFail. DB faults bubble
     * to the 500 path; only the genuine missing-PK case becomes 404.
     */
    private function findOrFail(int $id): HistoricalLocation
    {
        /** @var HistoricalLocation|null $row */
        $row = HistoricalLocation::query()->find($id);

        if ($row === null) {
            throw NotFoundException::forEntity('HistoricalLocations', $id);
        }

        return $row;
    }

    /**
     * Resolve a Thing by primary key or throw STA-404 (parent lookup).
     *
     * reason: STA-017 — see ThingController::findOrFail.
     */
    private function findThingOrFail(int $id): Thing
    {
        /** @var Thing|null $thing */
        $thing = Thing::query()->find($id);

        if ($thing === null) {
            throw NotFoundException::forEntity('Things', $id);
        }

        return $thing;
    }

    /**
     * Resolve a Location by primary key or throw STA-404 (inline write ref).
     *
     * reason: STA-017 — see ThingController::findOrFail.
     */
    private function findLocationOrFail(int $id): Location
    {
        /** @var Location|null $location */
        $location = Location::query()->find($id);

        if ($location === null) {
            throw NotFoundException::forEntity('Locations', $id);
        }

        return $location;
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
