<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\ConflictException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Requests\ReplaceFeatureOfInterestRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\StoreFeatureOfInterestRequest;
use Collaborall\TestbedSensordataServer\Http\Requests\UpdateFeatureOfInterestRequest;
use Collaborall\TestbedSensordataServer\Http\Resources\FeatureOfInterestCollection;
use Collaborall\TestbedSensordataServer\Http\Resources\FeatureOfInterestResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * HTTP entry point for the `FeaturesOfInterest` entity set.
 *
 * Implements OGC 15-078r6 § 8.2.8 (FeatureOfInterest entity) and § 9.3
 * (CRUD semantics). Second adopter of the PostGIS geometry pipeline locked
 * by STA-003 (Location); the controller shape is structurally identical to
 * `LocationController` with the geometry attribute renamed (`feature`
 * instead of `location`) and the nested-path actions deferred.
 *
 * Nested-path actions are intentionally absent in STA-009. The OGC § 8.2.8
 * navigation properties surface two paths:
 *  - `Observations({id})/FeatureOfInterest` — singleton inverse navigation
 *  - `FeaturesOfInterest({id})/Observations` — collection navigation
 *
 * Both depend on the Observation entity (STA-008) which has not yet
 * landed; the routes are not registered today so callers receive a clean
 * routing-layer 404 rather than a half-wired endpoint that always fails.
 * STA-008 will add the navigation routes plus the controller method(s)
 * (`forObservation`, `observations` etc.) when it implements Observation.
 *
 * Only `$top` / `$skip` paging is honoured; the remaining OData query
 * options land in STA-010.
 */
final readonly class FeatureOfInterestController
{
    use HandlesODataQuery;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->resolvePaging($request);

        $base = FeatureOfInterest::query();
        $this->applyODataQuery($base, $request, FeatureOfInterest::class);

        $total = (int) (clone $base)->count();
        $base = $this->applyDefaultOrderBy($base, $request, 'id');

        /** @var Collection<int, FeatureOfInterest> $features */
        $features = $base
            ->skip($skip)
            ->take($top)
            ->get();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('FeaturesOfInterest', $this->mergeODataIntoPaging($request, [
                '$top' => $top,
                '$skip' => $skip + $top,
            ]))
            : null;

        $collection = new FeatureOfInterestCollection(
            $features,
            total: $total,
            nextLink: $nextLink,
        );
        $collection->expanded($this->expandedRelations($request));
        $collection->selected($this->selectedProperties($request));

        return $this->json($collection->toArray($request), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = FeatureOfInterest::query()->whereKey($id);
        $this->applyODataQuery($query, $request, FeatureOfInterest::class);

        $foi = $query->first();
        if ($foi === null) {
            throw NotFoundException::forEntity('FeaturesOfInterest', $id);
        }

        $resource = new FeatureOfInterestResource($foi);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(StoreFeatureOfInterestRequest $request): JsonResponse
    {
        /** @var array{name: string, description: string, encodingType: string, feature: array<string, mixed>, properties?: array<string, mixed>|null} $data */
        $data = $request->validated();

        $foi = FeatureOfInterest::query()->create($this->mapToColumns($data));
        // reason: the geometry cast emits a DB::raw ST_GeomFromGeoJSON
        // expression, which Eloquent stores verbatim in $attributes. After
        // INSERT the model's in-memory feature attribute is the Expression
        // object, not the round-tripped GeoJSON array — a refresh pulls the
        // stored geometry back through ST_AsGeoJSON and yields the canonical
        // shape we want to echo to the client. Same pattern as
        // LocationController::store from STA-003.
        $foi->refresh();

        $payload = new FeatureOfInterestResource($foi)->toArray($request);
        $id = $foi->id;

        return $this->json($payload, 201, [
            'Location' => $this->links->selfLink('FeaturesOfInterest', $id),
        ]);
    }

    public function update(UpdateFeatureOfInterestRequest $request, int $id): JsonResponse
    {
        $foi = $this->findOrFail($id);

        /** @var array<string, mixed> $data */
        $data = $request->validated();

        if ($data !== []) {
            $foi->fill($this->mapToColumns($data))->save();
        }

        return $this->json(new FeatureOfInterestResource($foi->refresh())->toArray($request), 200);
    }

    public function replace(ReplaceFeatureOfInterestRequest $request, int $id): JsonResponse
    {
        $foi = $this->findOrFail($id);

        /** @var array{name: string, description: string, encodingType: string, feature: array<string, mixed>, properties?: array<string, mixed>|null} $data */
        $data = $request->validated();

        // OGC 15-078r6 § 9.3.5 — PUT replaces the entity. Reset optional
        // fields the caller omitted so the stored state matches the body.
        // reason: `properties` is NOT NULL on `features_of_interest` (default
        // `'{}'`) per STA-009's migration brief — an omitted Map resets to
        // the empty OGC Map shape (ADR-0006), not to SQL NULL.
        $foi->fill([
            'name' => $data['name'],
            'description' => $data['description'],
            'encoding_type' => $data['encodingType'],
            'feature' => $data['feature'],
            'properties' => $data['properties'] ?? [],
        ])->save();

        return $this->json(new FeatureOfInterestResource($foi->refresh())->toArray($request), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $foi = $this->findOrFail($id);

        // reason: STA-008 introduced `observations.feature_of_interest_id` FK
        // with `ON DELETE RESTRICT` (OGC § 8.2.7 — Observations cannot be
        // orphaned). Pre-checking surfaces a structured STA-409 instead of
        // letting the Postgres 23503 bubble up. Same pattern as
        // ThingController / SensorController / ObservedPropertyController.
        $dependent = (int) Observation::query()->where('feature_of_interest_id', $id)->count();
        if ($dependent > 0) {
            throw ConflictException::forForeignKey(
                'FeaturesOfInterest',
                $id,
                'Cannot delete FeaturesOfInterest('.$id.') because '.$dependent.' dependent Observation(s) reference it.',
            );
        }

        $foi->delete();

        return $this->json([
            '@iot.id' => $id,
        ], 200);
    }

    /**
     * Inverse-navigation action — `GET /v1.1/Observations({id})/FeatureOfInterest`.
     *
     * OGC 15-078r6 § 9.2.4 + § 8.2.7. Returns the SINGLE FeatureOfInterest
     * associated with the given Observation. First adopter of the singleton-
     * nested `Route::staNavigation` shape (ADR-0008 forward-design with
     * `$routeAction = 'show'`).
     *
     * A missing Observation returns STA-404 on the Observations path. The
     * FoI is always present because the FK is NOT NULL on the Observations
     * table.
     */
    public function forObservation(Request $request, int $observationId): JsonResponse
    {
        // reason: STA-017 — narrow the not-found surface. DB faults bubble
        // to the 500 path; only the genuine missing-PK case becomes 404.
        /** @var Observation|null $observation */
        $observation = Observation::query()->find($observationId);

        if ($observation === null) {
            throw NotFoundException::forEntity('Observations', $observationId);
        }

        $foi = $this->findOrFail((int) $observation->feature_of_interest_id);

        return $this->json(new FeatureOfInterestResource($foi)->toArray($request), 200);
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
        if (array_key_exists('feature', $data)) {
            $columns['feature'] = $data['feature'];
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
     * Resolve a FeatureOfInterest by primary key or throw STA-404.
     *
     * reason: STA-017 — see ThingController::findOrFail. DB faults bubble
     * to the 500 path; only the genuine missing-PK case becomes 404.
     */
    private function findOrFail(int $id): FeatureOfInterest
    {
        /** @var FeatureOfInterest|null $foi */
        $foi = FeatureOfInterest::query()->find($id);

        if ($foi === null) {
            throw NotFoundException::forEntity('FeaturesOfInterest', $id);
        }

        return $foi;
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
            // OGC consumers see consistent number-type semantics. Same flag
            // as LocationController::json from STA-003.
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }
}
