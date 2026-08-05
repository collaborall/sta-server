<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Resources\ConfigurationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\DatastreamResource;
use Collaborall\TestbedSensordataServer\Http\Resources\DeviceModelResource;
use Collaborall\TestbedSensordataServer\Http\Resources\DeviceSecretResource;
use Collaborall\TestbedSensordataServer\Http\Resources\FeatureOfInterestResource;
use Collaborall\TestbedSensordataServer\Http\Resources\HistoricalLocationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\LocationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservedPropertyResource;
use Collaborall\TestbedSensordataServer\Http\Resources\SensorResource;
use Collaborall\TestbedSensordataServer\Http\Resources\TaskingCapabilityResource;
use Collaborall\TestbedSensordataServer\Http\Resources\TaskResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ThingResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\Navigation\NavigationMap;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Arbitrary-depth OGC SensorThings resource-path resolver.
 *
 * OGC 15-078r6 § 9.2.4 / § 9.3.2 mandate that navigation properties chain to
 * any depth: `Observations(1)/Datastream`, `.../Datastream/Thing`,
 * `.../Datastream/Thing/Locations`. The single-hop `Route::staNavigation()`
 * routes cover depth 1; wiring every deeper path explicitly is combinatorial,
 * so a catch-all route (registered last, after every specific route) funnels
 * multi-segment paths here and this controller walks the relationship graph
 * declared in {@see NavigationMap}.
 *
 * The walk resolves intermediate hops to a concrete parent entity, then renders
 * the terminal hop exactly like its single-hop equivalent: a to-one terminal
 * yields the related entity, a to-many terminal yields the OGC collection
 * envelope with full `$top`/`$skip`/`$filter`/`$orderby`/`$expand`/`$select`
 * support (reusing the same entity Resource classes and OData pipeline).
 */
final readonly class ResourcePathController
{
    use HandlesODataQuery;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function __invoke(Request $request, string $resourcePath): JsonResponse
    {
        $segments = $this->parseSegments($resourcePath);

        // The catch-all regex guarantees ≥2 segments, but guard defensively.
        if (count($segments) < 2) {
            throw BadRequestException::invalidQuery('Not a navigable resource path.', target: $resourcePath);
        }

        $root = $segments[0];
        $rootClass = NavigationMap::entityClass($root['set']);
        if ($rootClass === null) {
            throw BadRequestException::invalidQuery("Unknown entity set '{$root['set']}'.", target: $root['set']);
        }
        if ($root['id'] === null) {
            // A navigation path must be rooted in a single entity, not a
            // collection (`Things/Locations` is meaningless; `Things(1)/…` is).
            throw BadRequestException::invalidQuery(
                "Navigation must start from a single entity, e.g. {$root['set']}(1).",
                target: $root['set'],
            );
        }

        $model = $rootClass::query()->find($root['id']);
        if (! $model instanceof Model) {
            throw NotFoundException::forEntity($root['set'], $root['id']);
        }

        $currentSet = $root['set'];
        $count = count($segments);

        for ($i = 1; $i < $count; $i++) {
            $segment = $segments[$i];
            $navigation = $segment['set'];
            $isTerminal = $i === $count - 1;

            $targetSet = NavigationMap::targetSet($currentSet, $navigation);
            if ($targetSet === null) {
                throw BadRequestException::invalidQuery(
                    "'{$navigation}' is not a navigation property of {$currentSet}.",
                    target: $navigation,
                );
            }

            $relation = $model->{NavigationMap::relationMethod($navigation)}();
            if (! $relation instanceof Relation) {
                throw BadRequestException::invalidQuery(
                    "'{$navigation}' is not a navigable relation of {$currentSet}.",
                    target: $navigation,
                );
            }

            $isCollection = $relation instanceof HasMany || $relation instanceof BelongsToMany;

            if (! $isCollection) {
                // to-one navigation — singletons never carry a key in the path.
                if ($segment['id'] !== null) {
                    throw BadRequestException::invalidQuery(
                        "Navigation property '{$navigation}' is single-valued and takes no key.",
                        target: $navigation,
                    );
                }

                $related = $relation->getResults();
                if (! $related instanceof Model) {
                    // The advertised singleton link has no target (e.g. a
                    // nullable FK) — 404 against the parent, matching the
                    // single-hop controllers.
                    throw NotFoundException::forEntity($currentSet, $this->keyOf($model));
                }

                if ($isTerminal) {
                    return $this->json($this->projectEntity($targetSet, $related, $request), 200);
                }

                $model = $related;
                $currentSet = $targetSet;

                continue;
            }

            // to-many navigation.
            if ($isTerminal && $segment['id'] === null) {
                return $this->renderCollection($targetSet, $relation->getQuery(), $request, $resourcePath);
            }

            // A keyed collection segment (terminal member, or any intermediate
            // collection hop) selects one member; a bare intermediate
            // collection is ambiguous and rejected.
            if ($segment['id'] === null) {
                throw BadRequestException::invalidQuery(
                    "Navigation property '{$navigation}' is a collection; a key is required to traverse it (e.g. {$navigation}(1)).",
                    target: $navigation,
                );
            }

            $member = $relation->getQuery()->whereKey($segment['id'])->first();
            if (! $member instanceof Model) {
                throw NotFoundException::forEntity($targetSet, $segment['id']);
            }

            if ($isTerminal) {
                return $this->json($this->projectEntity($targetSet, $member, $request), 200);
            }

            $model = $member;
            $currentSet = $targetSet;
        }

        // Unreachable: the loop always returns on the terminal segment.
        throw BadRequestException::invalidQuery('Not a navigable resource path.', target: $resourcePath);
    }

    /**
     * Split `Observations(1)/Datastream/Thing` into ordered
     * `[{set, id}, ...]` segments. The catch-all regex has already validated
     * the grammar, so a segment that fails to parse is a server-side surprise
     * rather than user error — reject it as a 400 all the same.
     *
     * @return list<array{set: string, id: int|null}>
     */
    private function parseSegments(string $path): array
    {
        $segments = [];

        foreach (explode('/', $path) as $raw) {
            if (preg_match('/^([A-Za-z]+)(?:\((\d+)\))?$/', $raw, $m) !== 1) {
                throw BadRequestException::invalidQuery("Malformed path segment '{$raw}'.", target: $raw);
            }

            $segments[] = [
                'set' => $m[1],
                'id' => isset($m[2]) ? (int) $m[2] : null,
            ];
        }

        return $segments;
    }

    /**
     * Render a to-many terminal as the OGC collection envelope, applying the
     * full OData pipeline against the relation's (already parent-scoped) query.
     *
     * @param Builder<Model> $base
     */
    private function renderCollection(string $set, Builder $base, Request $request, string $resourcePath): JsonResponse
    {
        $entityClass = NavigationMap::entityClass($set);
        if ($entityClass === null) {
            throw BadRequestException::invalidQuery("Unknown entity set '{$set}'.", target: $set);
        }

        [$top, $skip] = $this->resolvePaging($request);

        $this->applyODataQuery($base, $request, $entityClass);

        $total = (int) (clone $base)->count();

        $table = new $entityClass()->getTable();
        $base = $this->applyDefaultOrderBy($base, $request, $table.'.id');

        $rows = $base->skip($skip)->take($top)->get();

        $value = [];
        foreach ($rows as $row) {
            $value[] = $this->projectEntity($set, $row, $request);
        }

        $payload = [
            '@iot.count' => $total,
            'value' => $value,
        ];

        if ($skip + $top < $total) {
            $payload['@iot.nextLink'] = $this->links->pathLink(
                $resourcePath,
                $this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]),
            );
        }

        return $this->json($payload, 200);
    }

    /**
     * Render one entity through its own Resource, honouring `$expand`/`$select`.
     * The per-set `match` keeps every arm concretely typed so the shared
     * projection stays type-safe without a marker interface on all 13 resources.
     *
     * @return array<string, mixed>
     */
    private function projectEntity(string $set, Model $model, Request $request): array
    {
        $expanded = $this->expandedRelations($request);
        $selected = $this->selectedProperties($request);

        return match ($set) {
            'Things' => new ThingResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'Locations' => new LocationResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'HistoricalLocations' => new HistoricalLocationResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'Datastreams' => new DatastreamResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'Sensors' => new SensorResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'ObservedProperties' => new ObservedPropertyResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'Observations' => new ObservationResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'FeaturesOfInterest' => new FeatureOfInterestResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'DeviceModels' => new DeviceModelResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'Configurations' => new ConfigurationResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'DeviceSecrets' => new DeviceSecretResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'TaskingCapabilities' => new TaskingCapabilityResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            'Tasks' => new TaskResource($model)->expanded($expanded)->selected($selected)->toArray($request),
            default => throw BadRequestException::invalidQuery("Unknown entity set '{$set}'.", target: $set),
        };
    }

    private function keyOf(Model $model): int
    {
        $key = $model->getKey();

        return is_numeric($key) ? (int) $key : 0;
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
     * @param array<string, mixed> $payload
     */
    private function json(array $payload, int $status): JsonResponse
    {
        return new JsonResponse(
            data: $payload,
            status: $status,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }
}
