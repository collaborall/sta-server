<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\Configuration;
use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\DeviceSecret;
use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\ConflictException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Requests\ReplaceThingRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\StoreThingRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\UpdateThingRequest;
use Collaborall\TestbedSensordataServer\Http\Resources\ThingCollection;
use Collaborall\TestbedSensordataServer\Http\Resources\ThingResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * HTTP entry point for the `Things` entity set.
 *
 * Implements OGC 15-078r6 § 8.2.1 (Thing entity) and § 9.3 (resource path,
 * CRUD semantics, paging). Only `$top` and `$skip` are honoured here; the
 * remaining OData query options land in STA-010 once the parser exists.
 */
final readonly class ThingController
{
    use HandlesODataQuery;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->resolvePaging($request);

        // reason: applyODataQuery() mutates the builder with parameter-
        // bound where() clauses per ADR-0013. The count query is taken
        // from a clone so the limit/offset added below for pagination
        // doesn't bleed into the total.
        $base = Thing::query();
        $this->applyODataQuery($base, $request, Thing::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'id');

        /** @var Collection<int, Thing> $things */
        $things = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('Things', $this->mergeODataIntoPaging($request, [
                '$top' => $top,
                '$skip' => $skip + $top,
            ]))
            : null;

        $collection = new ThingCollection(
            $things,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = Thing::query()->whereKey($id);
        $this->applyODataQuery($query, $request, Thing::class);

        $thing = $query->first();
        if ($thing === null) {
            throw NotFoundException::forEntity('Things', $id);
        }

        $resource = new ThingResource($thing);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    /**
     * OGC 15-078r6 § 8.2.4 — `Datastreams({id})/Thing` singleton navigation.
     * The DatastreamResource advertises this link, so the route must resolve
     * the related Thing rather than 405/404.
     */
    public function forDatastream(Request $request, int $datastreamId): JsonResponse
    {
        /** @var Datastream|null $datastream */
        $datastream = Datastream::query()->find($datastreamId);

        if ($datastream === null) {
            throw NotFoundException::forEntity('Datastreams', $datastreamId);
        }

        $thing = $this->findOrFail((int) $datastream->thing_id);

        return $this->json(new ThingResource($thing)->toArray($request), 200);
    }

    /**
     * OGC 15-078r6 § 8.2.3 — `HistoricalLocations({id})/Thing` singleton
     * navigation. HistoricalLocationResource advertises this link.
     */
    public function forHistoricalLocation(Request $request, int $historicalLocationId): JsonResponse
    {
        /** @var HistoricalLocation|null $historicalLocation */
        $historicalLocation = HistoricalLocation::query()->find($historicalLocationId);

        if ($historicalLocation === null) {
            throw NotFoundException::forEntity('HistoricalLocations', $historicalLocationId);
        }

        $thing = $this->findOrFail((int) $historicalLocation->thing_id);

        return $this->json(new ThingResource($thing)->toArray($request), 200);
    }

    /**
     * OGC 15-078r6 § 8.2.5 (RQ3 §1.8) — `TaskingCapabilities({id})/Thing`
     * singleton navigation. TaskingCapabilityResource advertises this link.
     */
    public function forTaskingCapability(Request $request, int $capabilityId): JsonResponse
    {
        /** @var TaskingCapability|null $capability */
        $capability = TaskingCapability::query()->find($capabilityId);

        if ($capability === null) {
            throw NotFoundException::forEntity('TaskingCapabilities', $capabilityId);
        }

        $thing = $this->findOrFail((int) $capability->thing_id);

        return $this->json(new ThingResource($thing)->toArray($request), 200);
    }

    /**
     * RQ3 §1.8 — `Configurations({id})/Thing` singleton navigation. The FK is
     * nullable; a Configuration with no Thing yields STA-404 so the response
     * is uniform with the other "no such relation" paths.
     */
    public function forConfiguration(Request $request, int $configurationId): JsonResponse
    {
        /** @var Configuration|null $configuration */
        $configuration = Configuration::query()->find($configurationId);

        if ($configuration === null) {
            throw NotFoundException::forEntity('Configurations', $configurationId);
        }

        if ($configuration->thing_id === null) {
            throw NotFoundException::forEntity('Configurations', $configurationId);
        }

        $thing = $this->findOrFail((int) $configuration->thing_id);

        return $this->json(new ThingResource($thing)->toArray($request), 200);
    }

    /**
     * RQ3 §1.8 — `DeviceSecrets({id})/Thing` singleton navigation.
     * DeviceSecretResource advertises this link.
     */
    public function forDeviceSecret(Request $request, int $secretId): JsonResponse
    {
        /** @var DeviceSecret|null $secret */
        $secret = DeviceSecret::query()->find($secretId);

        if ($secret === null) {
            throw NotFoundException::forEntity('DeviceSecrets', $secretId);
        }

        $thing = $this->findOrFail((int) $secret->thing_id);

        return $this->json(new ThingResource($thing)->toArray($request), 200);
    }

    /**
     * OGC 15-078r6 § 8.2.1.1 — `Locations({id})/Things` collection navigation.
     * The inverse of `Things({id})/Locations`; LocationResource advertises
     * `Things@iot.navigationLink`.
     */
    public function forLocation(Request $request, int $locationId): JsonResponse
    {
        /** @var Location|null $location */
        $location = Location::query()->find($locationId);

        if ($location === null) {
            throw NotFoundException::forEntity('Locations', $locationId);
        }

        [$top, $skip] = $this->resolvePaging($request);

        $base = $location->things()->getQuery();
        $this->applyODataQuery($base, $request, Thing::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'things.id');

        /** @var Collection<int, Thing> $things */
        $things = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->navigationLink('Locations', $location->id, 'Things').'?'.
                http_build_query($this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        $collection = new ThingCollection($things, total: $total, nextLink: $nextLink);
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    public function store(StoreThingRequest $request): JsonResponse
    {
        /** @var array<string, mixed> $data */
        $data = $request->validated();

        $thing = DB::connection('pgsql_sta')->transaction(function () use ($data): Thing {
            $created = Thing::query()->create($this->mapRq3Columns($this->withoutNavigationKeys($data)));

            // OGC § 8.2 navigation link-by-reference — attach the supplied
            // existing Locations to the pivot (fires the § 8.2.3
            // HistoricalLocation trigger via the pivot observer).
            $locationIds = $this->locationReferenceIds($data);
            if ($locationIds !== []) {
                $created->locations()->attach($locationIds);
            }

            return $created;
        });

        $payload = new ThingResource($thing)->toArray($request);
        $id = $thing->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('Things', $id),
        ]);
    }

    public function update(UpdateThingRequest $request, int $id): JsonResponse
    {
        $thing = $this->findOrFail($id);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        DB::connection('pgsql_sta')->transaction(function () use ($thing, $data): void {
            $columns = $this->mapRq3Columns($this->withoutNavigationKeys($data));
            if ($columns !== []) {
                $thing->fill($columns)->save();
            }

            // PATCH semantics — only touch the pivot when `Locations` is
            // present in the body; sync to the supplied set.
            if (array_key_exists('Locations', $data)) {
                $thing->locations()->sync($this->locationReferenceIds($data));
            }
        });

        return $this->json(new ThingResource($thing->refresh())->toArray($request), 200);
    }

    public function replace(ReplaceThingRequest $request, int $id): JsonResponse
    {
        $thing = $this->findOrFail($id);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        DB::connection('pgsql_sta')->transaction(function () use ($thing, $data): void {
            // OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Reset nullable
            // fields the caller omitted so the stored state matches the body.
            $thing->fill([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'properties' => $data['properties'] ?? null,
                // RQ3 §1.1 — PUT resets `type` to its DB default and clears the
                // controlling connector when the body omits them.
                'type' => isset($data['type']) && is_string($data['type']) ? $data['type'] : 'device',
                'controlling_connector_id' => $data['controllingConnectorId'] ?? null,
            ])->save();

            // PUT replaces the full representation — sync the pivot to the
            // supplied set, clearing existing links when `Locations` is omitted.
            $thing->locations()->sync($this->locationReferenceIds($data));
        });

        return $this->json(new ThingResource($thing->refresh())->toArray($request), 200);
    }

    /**
     * Extract the integer ids from a validated `Locations` link-by-reference
     * array (`[{"@iot.id": N}, ...]`). Returns an empty list when the key is
     * absent.
     *
     * @param array<string, mixed> $data
     * @return list<int>
     */
    private function locationReferenceIds(array $data): array
    {
        $refs = $data['Locations'] ?? null;
        if (! is_array($refs)) {
            return [];
        }

        $ids = [];
        foreach ($refs as $ref) {
            if (! is_array($ref)) {
                continue;
            }
            $rawId = $ref['@iot.id'] ?? null;
            if (is_int($rawId) || (is_string($rawId) && ctype_digit($rawId))) {
                $ids[] = (int) $rawId;
            }
        }

        return $ids;
    }

    /**
     * Drop navigation keys (e.g. `Locations`) from a validated payload so
     * only column data reaches {@see mapRq3Columns()} / `fill()`.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function withoutNavigationKeys(array $data): array
    {
        unset($data['Locations']);

        return $data;
    }

    public function destroy(int $id): JsonResponse
    {
        $thing = $this->findOrFail($id);

        // reason: STA-005 introduced `datastreams.thing_id` FK with
        // `ON DELETE RESTRICT` (OGC § 8.2.4 — Datastreams cannot be
        // orphaned). Pre-checking the dependent count surfaces a
        // structured STA-409 instead of letting the Postgres 23503 error
        // bubble up. This is intentionally not race-condition-free; a
        // concurrent Datastream insert between the check and the delete
        // would still raise the Postgres FK error, which the framework's
        // default handler maps to a 500 — acceptable for v1 since
        // Datastream insert volume is low and the race window is tiny.
        $dependent = (int) Datastream::query()->where('thing_id', $id)->count();
        if ($dependent > 0) {
            throw ConflictException::forForeignKey(
                'Things',
                $id,
                'Cannot delete Things('.$id.') because '.$dependent.' dependent Datastream(s) reference it.',
            );
        }

        $thing->delete();

        return $this->json([
            '@iot.id' => $id,
        ], 200);
    }

    /**
     * RQ3 §1.8 — `Things({id})/ControllingConnector` singleton nested path.
     * Only meaningful for `type='device'`; for other types we still surface a
     * 404 when the FK is null so clients get a uniform "no such relation"
     * response rather than an empty object.
     */
    public function controllingConnectorForThing(Request $request, int $id): JsonResponse
    {
        $thing = $this->findOrFail($id);

        if ($thing->controlling_connector_id === null) {
            throw NotFoundException::forEntity('Things', $id);
        }

        $connector = Thing::query()->find($thing->controlling_connector_id);
        if ($connector === null) {
            throw NotFoundException::forEntity('Things', (int) $thing->controlling_connector_id);
        }

        return $this->json(new ThingResource($connector)->toArray($request), 200);
    }

    /**
     * RQ3 §1.8 — `Things({id})/ControlledDevices` collection nested path.
     * Returns the Things whose `controlling_connector_id` points at this Thing.
     */
    public function controlledDevicesForThing(Request $request, int $id): JsonResponse
    {
        $this->findOrFail($id);

        [$top, $skip] = $this->resolvePaging($request);

        $base = Thing::query()->where('controlling_connector_id', $id);
        $total = (int) (clone $base)->count();

        /** @var Collection<int, Thing> $things */
        $things = $base->orderBy('id')->skip($skip)->take($top)->get();

        $collection = new ThingCollection($things, total: $total, nextLink: null);

        return $this->json($collection->toArray($request), 200);
    }

    /**
     * Translate RQ3 PascalCase keys (`controllingConnectorId`) to snake_case
     * Eloquent columns. The base OGC keys (`name`, `description`,
     * `properties`) already match column names and are passed through. The
     * `type` key happens to coincide.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function mapRq3Columns(array $data): array
    {
        if (array_key_exists('controllingConnectorId', $data)) {
            $data['controlling_connector_id'] = $data['controllingConnectorId'];
            unset($data['controllingConnectorId']);
        }

        return $data;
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
     * Resolve a Thing by primary key or throw STA-404.
     *
     * reason: STA-017 — narrow the not-found surface to the actual
     * not-found case. `Model::find()` returns null for a missing PK
     * (no exception), so a try/catch around the call would only catch
     * genuine DB faults (connection failure, query error). Those must
     * NOT be translated to 404; they bubble up so Laravel's default
     * handler surfaces them as 500 — masking outages as "not found"
     * is the operator-signal-loss bug STA-017 fixes.
     */
    private function findOrFail(int $id): Thing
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
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
