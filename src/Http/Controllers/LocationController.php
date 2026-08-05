<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Requests\ReplaceLocationRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\StoreLocationRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\UpdateLocationRequest;
use Collaborall\TestbedSensordataServer\Http\Resources\LocationCollection;
use Collaborall\TestbedSensordataServer\Http\Resources\LocationResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP entry point for the `Locations` entity set.
 *
 * Implements OGC 15-078r6 § 8.2.2 (Location entity), § 9.3 (CRUD semantics)
 * and § 8.2.1.1 (Thing↔Location relationship — backs the
 * `Things({id})/Locations` nested-path route via `forThing`).
 *
 * Only `$top` / `$skip` paging is honoured; the remaining OData query
 * options land in STA-010.
 */
final readonly class LocationController
{
    use HandlesODataQuery;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->resolvePaging($request);

        $base = Location::query();
        $this->applyODataQuery($base, $request, Location::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'id');

        /** @var Collection<int, Location> $locations */
        $locations = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('Locations', $this->mergeODataIntoPaging($request, [
                '$top' => $top,
                '$skip' => $skip + $top,
            ]))
            : null;

        $collection = new LocationCollection(
            $locations,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = Location::query()->whereKey($id);
        $this->applyODataQuery($query, $request, Location::class);

        $location = $query->first();
        if ($location === null) {
            throw NotFoundException::forEntity('Locations', $id);
        }

        $resource = new LocationResource($location);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(StoreLocationRequest $request): JsonResponse
    {
        /** @var array{name: string, description?: string|null, encodingType: string, location: array<string, mixed>, properties?: array<string, mixed>|null} $data */
        $data = $request->validated();

        $location = Location::query()->create($this->mapToColumns($data));
        // reason: the geometry cast emits a DB::raw ST_GeomFromGeoJSON
        // expression, which Eloquent stores verbatim in $attributes. After
        // INSERT the model's in-memory location attribute is the Expression
        // object, not the round-tripped GeoJSON array — a refresh pulls the
        // stored geometry back through ST_AsGeoJSON and yields the canonical
        // shape we want to echo to the client.
        $location->refresh();

        $payload = new LocationResource($location)->toArray($request);
        $id = $location->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('Locations', $id),
        ]);
    }

    public function update(UpdateLocationRequest $request, int $id): JsonResponse
    {
        $location = $this->findOrFail($id);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        if ($data !== []) {
            $location->fill($this->mapToColumns($data))->save();
        }

        return $this->json(new LocationResource($location->refresh())->toArray($request), 200);
    }

    public function replace(ReplaceLocationRequest $request, int $id): JsonResponse
    {
        $location = $this->findOrFail($id);

        /** @var array{name: string, description?: string|null, encodingType: string, location: array<string, mixed>, properties?: array<string, mixed>|null} $data */
        $data = $request->validated();

        // OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Reset nullable
        // fields the caller omitted so the stored state matches the body.
        $location->fill([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'encoding_type' => $data['encodingType'],
            'location' => $data['location'],
            'properties' => $data['properties'] ?? null,
        ])->save();

        return $this->json(new LocationResource($location->refresh())->toArray($request), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $location = $this->findOrFail($id);
        $location->delete();

        return $this->json([
            '@iot.id' => $id,
        ], 200);
    }

    /**
     * Nested-path action — `GET /v1.1/Things({id})/Locations`.
     *
     * OGC 15-078r6 § 9.2.4 (resource paths) + § 8.2.1.1 — returns the
     * collection of Locations associated with the given Thing. A missing
     * parent Thing returns STA-404 (the nested path is rooted in the
     * parent's existence).
     */
    public function forThing(Request $request, int $thingId): JsonResponse
    {
        $thing = $this->findThingOrFail($thingId);

        [$top, $skip] = $this->resolvePaging($request);

        $base = $thing->locations()->getQuery();
        // reason: BelongsToMany's underlying Eloquent\Builder is the right
        // surface for OData filtering — applyODataQuery walks the same
        // entity property map regardless of whether the query is rooted at
        // a model or a relation.
        $this->applyODataQuery($base, $request, Location::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'locations.id');

        /** @var Collection<int, Location> $locations */
        $locations = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->navigationLink('Things', $thing->id, 'Locations').'?'.
                http_build_query($this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        $collection = new LocationCollection(
            $locations,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    /**
     * Nested-path action — `GET /v1.1/HistoricalLocations({id})/Locations`.
     *
     * OGC 15-078r6 § 8.2.3 — the Locations captured in a HistoricalLocation
     * snapshot. HistoricalLocationResource advertises this link; a missing
     * parent HistoricalLocation returns STA-404.
     */
    public function forHistoricalLocation(Request $request, int $historicalLocationId): JsonResponse
    {
        /** @var HistoricalLocation|null $historicalLocation */
        $historicalLocation = HistoricalLocation::query()->find($historicalLocationId);

        if ($historicalLocation === null) {
            throw NotFoundException::forEntity('HistoricalLocations', $historicalLocationId);
        }

        [$top, $skip] = $this->resolvePaging($request);

        $base = $historicalLocation->locations()->getQuery();
        $this->applyODataQuery($base, $request, Location::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'locations.id');

        /** @var Collection<int, Location> $locations */
        $locations = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->navigationLink('HistoricalLocations', $historicalLocation->id, 'Locations').'?'.
                http_build_query($this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        $collection = new LocationCollection(
            $locations,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    /**
     * Deep-insert action — `POST /v1.1/Things({id})/Locations`.
     *
     * OGC 15-078r6 § 9.2.6 — creates a Location and links it to the parent
     * Thing in one request. The `thing_locations` pivot insert fires the
     * § 8.2.3 HistoricalLocation trigger via ThingLocationPivotObserver, so a
     * HistoricalLocation snapshot is recorded automatically. A missing parent
     * Thing returns STA-404.
     */
    public function storeForThing(StoreLocationRequest $request, int $thingId): JsonResponse
    {
        $thing = $this->findThingOrFail($thingId);

        /** @var array{name: string, description?: string|null, encodingType: string, location: array<string, mixed>, properties?: array<string, mixed>|null} $data */
        $data = $request->validated();

        $location = Location::query()->create($this->mapToColumns($data));
        // reason: same round-trip refresh as store() — the geometry cast stores
        // a DB::raw expression, so re-read the canonical GeoJSON before echoing.
        $location->refresh();

        // Link + fire the § 8.2.3 HistoricalLocation trigger via the pivot
        // observer (attach records a `thing_locations` insert).
        $thing->locations()->attach($location->id);

        $payload = new LocationResource($location)->toArray($request);
        $id = $location->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('Locations', $id),
        ]);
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
        if (array_key_exists('location', $data)) {
            $columns['location'] = $data['location'];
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
     * Resolve a Location by primary key or throw STA-404.
     *
     * reason: STA-017 — see ThingController::findOrFail. DB faults bubble
     * to the 500 path; only the genuine missing-PK case becomes 404.
     */
    private function findOrFail(int $id): Location
    {
        /** @var Location|null $location */
        $location = Location::query()->find($id);

        if ($location === null) {
            throw NotFoundException::forEntity('Locations', $id);
        }

        return $location;
    }

    /**
     * Resolve a Thing by primary key or throw STA-404 (parent lookup for
     * the `Things({id})/Locations` nested-path routes).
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
            // reason: PRESERVE_ZERO_FRACTION keeps float coordinates with
            // whole-number values serialised as JSON floats (`5.0`, not `5`).
            // The PostGisGeometry cast already normalises round-trip values
            // to PHP floats; this flag preserves that shape on the wire so
            // OGC consumers see consistent number-type semantics.
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }
}
