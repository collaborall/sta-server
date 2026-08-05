<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;
use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\ConflictException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Requests\ReplaceDatastreamRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\StoreDatastreamRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\UpdateDatastreamRequest;
use Collaborall\TestbedSensordataServer\Http\Resources\DatastreamCollection;
use Collaborall\TestbedSensordataServer\Http\Resources\DatastreamResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP entry point for the `Datastreams` entity set.
 *
 * Implements OGC 15-078r6 § 8.2.4 (Datastream entity), § 9.3 (CRUD semantics)
 * and § 8.2 (nested navigation paths — backs `Things({id})/Datastreams`,
 * `Sensors({id})/Datastreams` and `ObservedProperties({id})/Datastreams` via
 * the three nested actions below).
 *
 * Only `$top` / `$skip` paging is honoured; the remaining OData query
 * options land in STA-010.
 */
final readonly class DatastreamController
{
    use HandlesODataQuery;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->resolvePaging($request);

        $base = Datastream::query();
        $this->applyODataQuery($base, $request, Datastream::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'id');

        /** @var Collection<int, Datastream> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('Datastreams', $this->mergeODataIntoPaging($request, [
                '$top' => $top,
                '$skip' => $skip + $top,
            ]))
            : null;

        $collection = new DatastreamCollection(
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
        $query = Datastream::query()->whereKey($id);
        $this->applyODataQuery($query, $request, Datastream::class);

        $row = $query->first();
        if ($row === null) {
            throw NotFoundException::forEntity('Datastreams', $id);
        }

        $resource = new DatastreamResource($row);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(StoreDatastreamRequest $request): JsonResponse
    {
        /** @var array{name: string, description: string, unitOfMeasurement: array<string, mixed>, observationType: string, observedArea?: array<string, mixed>|null, properties?: array<string, mixed>|null, Thing: array{'@iot.id': int}, Sensor: array{'@iot.id': int}, ObservedProperty: array{'@iot.id': int}} $data */
        $data = $request->validated();

        $row = Datastream::query()->create($this->mapToColumns($data));
        // reason: the PostGisGeometry cast emits a DB::raw ST_GeomFromGeoJSON
        // expression when observed_area is supplied; a refresh pulls the
        // stored geometry back through ST_AsGeoJSON so the response echoes
        // the canonical round-tripped shape. Same pattern as LocationController.
        $row->refresh();

        $payload = new DatastreamResource($row)->toArray($request);
        $id = $row->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('Datastreams', $id),
        ]);
    }

    public function update(UpdateDatastreamRequest $request, int $id): JsonResponse
    {
        $row = $this->findOrFail($id);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        if ($data !== []) {
            $row->fill($this->mapToColumns($data))->save();
        }

        return $this->json(new DatastreamResource($row->refresh())->toArray($request), 200);
    }

    public function replace(ReplaceDatastreamRequest $request, int $id): JsonResponse
    {
        $row = $this->findOrFail($id);

        /** @var array{name: string, description: string, unitOfMeasurement: array<string, mixed>, observationType: string, observedArea?: array<string, mixed>|null, properties?: array<string, mixed>|null, Thing: array{'@iot.id': int}, Sensor: array{'@iot.id': int}, ObservedProperty: array{'@iot.id': int}} $data */
        $data = $request->validated();

        // OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Reset nullable
        // fields the caller omitted so the stored state matches the body.
        $row->fill([
            'name' => $data['name'],
            'description' => $data['description'],
            'unit_of_measurement' => $data['unitOfMeasurement'],
            'observation_type' => $data['observationType'],
            'observed_area' => $data['observedArea'] ?? null,
            'properties' => $data['properties'] ?? null,
            'thing_id' => $data['Thing']['@iot.id'],
            'sensor_id' => $data['Sensor']['@iot.id'],
            'observed_property_id' => $data['ObservedProperty']['@iot.id'],
        ])->save();

        return $this->json(new DatastreamResource($row->refresh())->toArray($request), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $row = $this->findOrFail($id);

        // reason: STA-008 introduced `observations.datastream_id` FK with
        // `ON DELETE RESTRICT` (OGC § 8.2.7 — Observations cannot be
        // orphaned). Pre-checking surfaces a structured STA-409 with
        // `target: Datastreams(N)`; same pattern as Thing/Sensor/OP
        // controllers from STA-005.
        $dependent = (int) Observation::query()->where('datastream_id', $id)->count();
        if ($dependent > 0) {
            throw ConflictException::forForeignKey(
                'Datastreams',
                $id,
                'Cannot delete Datastreams('.$id.') because '.$dependent.' dependent Observation(s) reference it.',
            );
        }

        $row->delete();

        return $this->json([
            '@iot.id' => $id,
        ], 200);
    }

    /**
     * Nested-path action — `GET /v1.1/Things({id})/Datastreams`.
     *
     * OGC 15-078r6 § 9.2.4 + § 8.2.4 — returns the Datastreams attached to
     * the given Thing. A missing parent Thing returns STA-404.
     */
    public function forThing(Request $request, int $thingId): JsonResponse
    {
        $thing = $this->findThingOrFail($thingId);

        [$top, $skip] = $this->resolvePaging($request);

        $base = $thing->datastreams()->getQuery();
        $this->applyODataQuery($base, $request, Datastream::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'datastreams.id');

        /** @var Collection<int, Datastream> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top)
            ->get();

        return $this->emitNestedCollection($request, $rows, $total, $top, $skip, 'Things', $thing->id);
    }

    /**
     * Nested-path action — `GET /v1.1/Sensors({id})/Datastreams`.
     *
     * OGC 15-078r6 § 9.2.4 + § 8.2.4 — returns the Datastreams attached to
     * the given Sensor. A missing parent Sensor returns STA-404.
     */
    public function forSensor(Request $request, int $sensorId): JsonResponse
    {
        $sensor = $this->findSensorOrFail($sensorId);

        [$top, $skip] = $this->resolvePaging($request);

        $base = $sensor->datastreams()->getQuery();
        $this->applyODataQuery($base, $request, Datastream::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'datastreams.id');

        /** @var Collection<int, Datastream> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top)
            ->get();

        return $this->emitNestedCollection($request, $rows, $total, $top, $skip, 'Sensors', $sensor->id);
    }

    /**
     * Nested-path action — `GET /v1.1/ObservedProperties({id})/Datastreams`.
     *
     * OGC 15-078r6 § 9.2.4 + § 8.2.4 — returns the Datastreams attached to
     * the given ObservedProperty. A missing parent returns STA-404.
     */
    public function forObservedProperty(Request $request, int $observedPropertyId): JsonResponse
    {
        $observedProperty = $this->findObservedPropertyOrFail($observedPropertyId);

        [$top, $skip] = $this->resolvePaging($request);

        $base = $observedProperty->datastreams()->getQuery();
        $this->applyODataQuery($base, $request, Datastream::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'datastreams.id');

        /** @var Collection<int, Datastream> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top)
            ->get();

        return $this->emitNestedCollection($request, $rows, $total, $top, $skip, 'ObservedProperties', $observedProperty->id);
    }

    /**
     * OGC 15-078r6 § 8.2.7 — `Observations({id})/Datastream` singleton
     * navigation. The ObservationResource advertises this link, so the route
     * must resolve the parent Datastream rather than 405/404 on a link the
     * server itself handed out.
     */
    public function forObservation(Request $request, int $observationId): JsonResponse
    {
        /** @var Observation|null $observation */
        $observation = Observation::query()->find($observationId);

        if ($observation === null) {
            throw NotFoundException::forEntity('Observations', $observationId);
        }

        $datastream = $this->findOrFail((int) $observation->datastream_id);

        return $this->json(new DatastreamResource($datastream)->toArray($request), 200);
    }

    /**
     * Shared emission flow for the three nested paths — takes the already-
     * fetched rows so each typed relation can be used directly at the call
     * site (PHPStan's HasMany template parameter is invariant on the
     * declaring model, so a single helper accepting the relation type would
     * not compose across Thing/Sensor/ObservedProperty).
     *
     * @param Collection<int, Datastream> $rows
     */
    private function emitNestedCollection(
        Request $request,
        Collection $rows,
        int $total,
        int $top,
        int $skip,
        string $navigationFrom,
        int $navigationFromId,
    ): JsonResponse {
        $nextLink = $skip + $top < $total
            ? $this->links->navigationLink($navigationFrom, $navigationFromId, 'Datastreams').'?'.
                http_build_query($this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        $collection = new DatastreamCollection(
            $rows,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    /**
     * Translate the OGC PascalCase request shape into the snake_case Eloquent
     * column names. Only keys actually present in `$data` are forwarded —
     * PATCH semantics demand we leave omitted columns untouched.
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
        if (array_key_exists('unitOfMeasurement', $data)) {
            $columns['unit_of_measurement'] = $data['unitOfMeasurement'];
        }
        if (array_key_exists('observationType', $data)) {
            $columns['observation_type'] = $data['observationType'];
        }
        if (array_key_exists('observedArea', $data)) {
            $columns['observed_area'] = $data['observedArea'];
        }
        if (array_key_exists('properties', $data)) {
            $columns['properties'] = $data['properties'];
        }
        if (isset($data['Thing']) && is_array($data['Thing']) && isset($data['Thing']['@iot.id'])) {
            /** @var int $thingId */
            $thingId = $data['Thing']['@iot.id'];
            $columns['thing_id'] = $thingId;
        }
        if (isset($data['Sensor']) && is_array($data['Sensor']) && isset($data['Sensor']['@iot.id'])) {
            /** @var int $sensorId */
            $sensorId = $data['Sensor']['@iot.id'];
            $columns['sensor_id'] = $sensorId;
        }
        if (isset($data['ObservedProperty']) && is_array($data['ObservedProperty']) && isset($data['ObservedProperty']['@iot.id'])) {
            /** @var int $observedPropertyId */
            $observedPropertyId = $data['ObservedProperty']['@iot.id'];
            $columns['observed_property_id'] = $observedPropertyId;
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
     * Resolve a Datastream by primary key or throw STA-404.
     *
     * reason: STA-017 — see ThingController::findOrFail. DB faults bubble
     * to the 500 path; only the genuine missing-PK case becomes 404.
     */
    private function findOrFail(int $id): Datastream
    {
        /** @var Datastream|null $row */
        $row = Datastream::query()->find($id);

        if ($row === null) {
            throw NotFoundException::forEntity('Datastreams', $id);
        }

        return $row;
    }

    /**
     * Resolve a Thing parent by primary key or throw STA-404.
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
     * Resolve a Sensor parent by primary key or throw STA-404.
     *
     * reason: STA-017 — see ThingController::findOrFail.
     */
    private function findSensorOrFail(int $id): Sensor
    {
        /** @var Sensor|null $sensor */
        $sensor = Sensor::query()->find($id);

        if ($sensor === null) {
            throw NotFoundException::forEntity('Sensors', $id);
        }

        return $sensor;
    }

    /**
     * Resolve an ObservedProperty parent by primary key or throw STA-404.
     *
     * reason: STA-017 — see ThingController::findOrFail.
     */
    private function findObservedPropertyOrFail(int $id): ObservedProperty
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
            // reason: PRESERVE_ZERO_FRACTION mirrors LocationController — the
            // PostGisGeometry cast normalises whole-number coordinates to
            // floats and this flag preserves the float type on the wire so
            // observedArea GeoJSON serialises consistently across the
            // PostGIS round-trip (ADR-0007).
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }
}
