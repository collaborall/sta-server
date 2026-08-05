<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Requests\ReplaceObservationRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\StoreObservationForDatastreamRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\StoreObservationRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\UpdateObservationRequest;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservationCollection;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservationResource;
use Collaborall\TestbedSensordataServer\Services\FeatureOfInterestResolver;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP entry point for the `Observations` entity set.
 *
 * Implements OGC 15-078r6 § 8.2.7 (Observation entity), § 9.3 (CRUD
 * semantics) and § 10.2.1 (FoI auto-resolution on insert). Backs two
 * nested-path routes via `forDatastream` and `forFeatureOfInterest`.
 *
 * Storage is the TimescaleDB hypertable defined in
 * `2026_05_19_000800_create_observations_table.php` (ADR-0011). The
 * controller uses Eloquent for single-row CRUD because the composite PK
 * `(id, phenomenon_time)` does not affect single-row lookup — `id` is
 * unique via the dedicated sequence. The `ObservationStore` service
 * carries the bulk-insert seam for the future bulk-POST endpoint.
 *
 * Only `$top` / `$skip` paging is honoured; remaining OData query options
 * land in STA-010.
 */
final readonly class ObservationController
{
    use HandlesODataQuery;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
        private FeatureOfInterestResolver $foiResolver,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->resolvePaging($request);

        $base = Observation::query();
        $this->applyODataQuery($base, $request, Observation::class);

        // OGC § 9.3.2.9 — only run the (expensive on the hypertable) COUNT(*)
        // when the client wants the inline count. Otherwise probe for a next
        // page with LIMIT $top + 1 instead of a full count.
        $total = $this->resolveCount($request, clone $base);
        $base = $this->applyDefaultOrderBy($base, $request, 'id');

        /** @var Collection<int, Observation> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top + 1)
            ->get();

        $hasMore = $rows->count() > $top;
        if ($hasMore) {
            /** @var Collection<int, Observation> $rows */
            $rows = $rows->slice(0, $top)->values();
        }

        $nextLink = $this->hasNextPage($total, $hasMore, $top, $skip)
            ? $this->links->collectionLink('Observations', $this->mergeODataIntoPaging($request, [
                '$top' => $top,
                '$skip' => $skip + $top,
            ]))
            : null;

        $collection = new ObservationCollection(
            $rows,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    /**
     * Decide whether a `@iot.nextLink` is warranted. When the count was
     * computed we page against it; when it was skipped ($count=false) we rely
     * on the `LIMIT $top + 1` probe (`$hasMore`).
     */
    private function hasNextPage(?int $total, bool $hasMore, int $top, int $skip): bool
    {
        if ($total !== null) {
            return $skip + $top < $total;
        }

        return $hasMore;
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = Observation::query()->whereKey($id);
        $this->applyODataQuery($query, $request, Observation::class);

        $row = $query->first();
        if ($row === null) {
            throw NotFoundException::forEntity('Observations', $id);
        }

        $resource = new ObservationResource($row);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(StoreObservationRequest $request): JsonResponse
    {
        /** @var array{phenomenonTime: string, resultTime?: string|null, result: mixed, resultQuality?: array<string, mixed>|null, parameters?: array<string, mixed>|null, Datastream: array{'@iot.id': int}, FeatureOfInterest?: array{'@iot.id': int}|null} $data */
        $data = $request->validated();

        $datastreamId = $data['Datastream']['@iot.id'];
        $providedFoiId = $data['FeatureOfInterest']['@iot.id'] ?? null;

        // OGC § 10.2.1 — auto-resolve the FoI from the Datastream's Thing's
        // current Location when the client did not supply one (ADR-0012).
        $foiId = $this->foiResolver->resolve($datastreamId, $providedFoiId);

        $row = Observation::query()->create($this->mapToColumns($data, $datastreamId, $foiId));
        // reason: refresh so the sequence-assigned id and the round-tripped
        // timestamps + JSONB columns reflect what's actually stored. The
        // result column has no Eloquent cast and is decoded by the resource.
        $row->refresh();

        $payload = new ObservationResource($row)->toArray($request);
        $id = $row->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('Observations', $id),
        ]);
    }

    /**
     * Nested-path create — `POST /v1.1/Datastreams({id})/Observations`.
     *
     * OGC 15-078r6 § 9.2.6 — POSTing to a navigation-link collection creates
     * the related entity with the parent link set from the URL. The Datastream
     * is taken from the path id (not the body); a conflicting body link is
     * rejected as STA-400 and a missing parent Datastream returns STA-404. The
     * FoI is auto-resolved per § 10.2.1 exactly as in `store()`.
     */
    public function storeForDatastream(StoreObservationForDatastreamRequest $request, int $datastreamId): JsonResponse
    {
        $this->findDatastreamOrFail($datastreamId);

        /** @var array{phenomenonTime: string, resultTime?: string|null, result: mixed, resultQuality?: array<string, mixed>|null, parameters?: array<string, mixed>|null, Datastream?: array{'@iot.id': int}|null, FeatureOfInterest?: array{'@iot.id': int}|null} $data */
        $data = $request->validated();

        // The URL identifies the parent. A body Datastream link is optional,
        // but if supplied it must agree with the URL id (OGC § 9.2.6).
        $bodyDatastreamId = $data['Datastream']['@iot.id'] ?? null;
        if ($bodyDatastreamId !== null && $bodyDatastreamId !== $datastreamId) {
            throw BadRequestException::invalidQuery(
                "The Datastream in the body (@iot.id {$bodyDatastreamId}) does not match the Datastream in the URL (@iot.id {$datastreamId}).",
                target: 'Datastream',
            );
        }

        $providedFoiId = $data['FeatureOfInterest']['@iot.id'] ?? null;
        $foiId = $this->foiResolver->resolve($datastreamId, $providedFoiId);

        $row = Observation::query()->create($this->mapToColumns($data, $datastreamId, $foiId));
        // reason: refresh for the sequence id + round-tripped timestamps/JSONB,
        // identical to store().
        $row->refresh();

        $payload = new ObservationResource($row)->toArray($request);
        $id = $row->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('Observations', $id),
        ]);
    }

    public function update(UpdateObservationRequest $request, int $id): JsonResponse
    {
        $row = $this->findOrFail($id);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        if ($data !== []) {
            $datastreamRef = $data['Datastream'] ?? null;
            $foiRef = $data['FeatureOfInterest'] ?? null;
            $newDatastreamId = is_array($datastreamRef) && isset($datastreamRef['@iot.id']) && is_int($datastreamRef['@iot.id'])
                ? $datastreamRef['@iot.id']
                : null;
            $newFoiId = is_array($foiRef) && isset($foiRef['@iot.id']) && is_int($foiRef['@iot.id'])
                ? $foiRef['@iot.id']
                : null;
            $row->fill($this->mapToColumns($data, $newDatastreamId, $newFoiId))->save();
        }

        return $this->json(new ObservationResource($row->refresh())->toArray($request), 200);
    }

    public function replace(ReplaceObservationRequest $request, int $id): JsonResponse
    {
        $row = $this->findOrFail($id);

        /** @var array{phenomenonTime: string, resultTime?: string|null, result: mixed, resultQuality?: array<string, mixed>|null, parameters?: array<string, mixed>|null, Datastream: array{'@iot.id': int}, FeatureOfInterest?: array{'@iot.id': int}|null} $data */
        $data = $request->validated();

        $datastreamId = $data['Datastream']['@iot.id'];
        $providedFoiId = $data['FeatureOfInterest']['@iot.id'] ?? null;

        $foiId = $this->foiResolver->resolve($datastreamId, $providedFoiId);

        // OGC § 9.3.5 — PUT replaces the entity. Reset nullable fields the
        // caller omitted so the stored state matches the body.
        $row->fill([
            'datastream_id' => $datastreamId,
            'feature_of_interest_id' => $foiId,
            'phenomenon_time' => $this->normaliseTime($data['phenomenonTime']),
            'result_time' => isset($data['resultTime'])
                ? $this->normaliseTime($data['resultTime'])
                : null,
            'result' => $this->encodeResult($data['result']),
            'result_quality' => $data['resultQuality'] ?? null,
            'parameters' => $data['parameters'] ?? null,
        ])->save();

        return $this->json(new ObservationResource($row->refresh())->toArray($request), 200);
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
     * Nested-path action — `GET /v1.1/Datastreams({id})/Observations`.
     *
     * OGC 15-078r6 § 9.2.4 + § 8.2.7. A missing parent Datastream returns
     * STA-404.
     */
    public function forDatastream(Request $request, int $datastreamId): JsonResponse
    {
        $datastream = $this->findDatastreamOrFail($datastreamId);

        [$top, $skip] = $this->resolvePaging($request);

        $base = $datastream->observations()->getQuery();
        $this->applyODataQuery($base, $request, Observation::class);

        $total = $this->resolveCount($request, clone $base);
        $base = $this->applyDefaultOrderBy($base, $request, 'observations.id');

        /** @var Collection<int, Observation> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top + 1)
            ->get();

        $hasMore = $rows->count() > $top;
        if ($hasMore) {
            /** @var Collection<int, Observation> $rows */
            $rows = $rows->slice(0, $top)->values();
        }

        return $this->emitNestedCollection($request, $rows, $total, $hasMore, $top, $skip, 'Datastreams', $datastream->id);
    }

    /**
     * Nested-path action — `GET /v1.1/FeaturesOfInterest({id})/Observations`.
     *
     * OGC 15-078r6 § 9.2.4 + § 8.2.7. A missing parent FoI returns STA-404.
     */
    public function forFeatureOfInterest(Request $request, int $foiId): JsonResponse
    {
        $foi = $this->findFeatureOfInterestOrFail($foiId);

        [$top, $skip] = $this->resolvePaging($request);

        $base = $foi->observations()->getQuery();
        $this->applyODataQuery($base, $request, Observation::class);

        $total = $this->resolveCount($request, clone $base);
        $base = $this->applyDefaultOrderBy($base, $request, 'observations.id');

        /** @var Collection<int, Observation> $rows */
        $rows = $base
            ->skip($skip)
            ->take($top + 1)
            ->get();

        $hasMore = $rows->count() > $top;
        if ($hasMore) {
            /** @var Collection<int, Observation> $rows */
            $rows = $rows->slice(0, $top)->values();
        }

        return $this->emitNestedCollection($request, $rows, $total, $hasMore, $top, $skip, 'FeaturesOfInterest', $foi->id);
    }

    /**
     * Shared emission flow for the two nested paths — pattern-locked by
     * the STA-005 DatastreamController helper (fetch at call site, emit
     * here) per the lessons-learned entry on HasMany invariance.
     *
     * @param Collection<int, Observation> $rows
     */
    private function emitNestedCollection(
        Request $request,
        Collection $rows,
        ?int $total,
        bool $hasMore,
        int $top,
        int $skip,
        string $navigationFrom,
        int $navigationFromId,
    ): JsonResponse {
        $nextLink = $this->hasNextPage($total, $hasMore, $top, $skip)
            ? $this->links->navigationLink($navigationFrom, $navigationFromId, 'Observations').'?'.
                http_build_query($this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        $collection = new ObservationCollection(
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
    private function mapToColumns(array $data, ?int $datastreamId, ?int $foiId): array
    {
        $columns = [];

        if (array_key_exists('phenomenonTime', $data)) {
            $columns['phenomenon_time'] = $this->normaliseTime($data['phenomenonTime']);
        }
        if (array_key_exists('resultTime', $data)) {
            $columns['result_time'] = $data['resultTime'] === null
                ? null
                : $this->normaliseTime($data['resultTime']);
        }
        if (array_key_exists('result', $data)) {
            $columns['result'] = $this->encodeResult($data['result']);
        }
        if (array_key_exists('resultQuality', $data)) {
            $columns['result_quality'] = $data['resultQuality'];
        }
        if (array_key_exists('parameters', $data)) {
            $columns['parameters'] = $data['parameters'];
        }
        if ($datastreamId !== null) {
            $columns['datastream_id'] = $datastreamId;
        }
        if ($foiId !== null) {
            $columns['feature_of_interest_id'] = $foiId;
        }

        return $columns;
    }

    /**
     * Encode the free-form `result` value to its JSON string representation
     * so Eloquent stores the raw JSON into JSONB without casting. Scalars
     * (numbers, strings, booleans) round-trip through JSON_encode → JSONB
     * → JSON_decode unchanged.
     */
    private function encodeResult(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * Reduce an OGC § 8.2.7 TimeInstant-or-TimeInterval to a single
     * TIMESTAMPTZ for the partition column.
     *
     * reason: TimescaleDB's hypertable partition key must be a single
     * point-in-time. For ISO 8601 intervals (`<start>/<end>`) we
     * partition on the start instant — the end is implied by the
     * Datastream's sampling resolution and is reconstructable from
     * combined `phenomenon_time` + `result_time` when needed. A future
     * ticket can add an `end_time` column if the testbed actually
     * surfaces interval-typed Observations; v1 stores the start.
     *
     * The validator (`Iso8601TimeOrInterval`) already guarantees the
     * value is either a valid instant or a valid `<start>/<end>` pair,
     * so the split here is safe.
     */
    private function normaliseTime(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        if (str_contains($value, '/')) {
            $parts = explode('/', $value, 2);

            return $parts[0];
        }

        return $value;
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
     * Resolve an Observation by primary key or throw STA-404.
     *
     * reason: STA-017 — see ThingController::findOrFail. DB faults bubble
     * to the 500 path; only the genuine missing-PK case becomes 404.
     */
    private function findOrFail(int $id): Observation
    {
        /** @var Observation|null $row */
        $row = Observation::query()->find($id);

        if ($row === null) {
            throw NotFoundException::forEntity('Observations', $id);
        }

        return $row;
    }

    /**
     * Resolve a Datastream parent by primary key or throw STA-404
     * (inline-write reference + nested-path lookup).
     *
     * reason: STA-017 — see ThingController::findOrFail.
     */
    private function findDatastreamOrFail(int $id): Datastream
    {
        /** @var Datastream|null $row */
        $row = Datastream::query()->find($id);

        if ($row === null) {
            throw NotFoundException::forEntity('Datastreams', $id);
        }

        return $row;
    }

    /**
     * Resolve a FeatureOfInterest parent by primary key or throw STA-404
     * (inline-write reference + nested-path lookup).
     *
     * reason: STA-017 — see ThingController::findOrFail.
     */
    private function findFeatureOfInterestOrFail(int $id): FeatureOfInterest
    {
        /** @var FeatureOfInterest|null $row */
        $row = FeatureOfInterest::query()->find($id);

        if ($row === null) {
            throw NotFoundException::forEntity('FeaturesOfInterest', $id);
        }

        return $row;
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
            // reason: PRESERVE_ZERO_FRACTION keeps float result values with
            // whole-number coordinates serialised as JSON floats — same flag
            // policy as DatastreamController to keep wire shapes consistent
            // across the API when geometry is part of an Observation's
            // result vector.
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }
}
