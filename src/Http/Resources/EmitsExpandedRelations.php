<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\ODataRequestAttributes;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;
use JsonSerializable;

/**
 * Per ADR-0013 (STA-010b subsequent revisions) every OGC SensorThings
 * resource needs to choose, for each navigation property it emits, between
 * the default `<Rel>@iot.navigationLink` (client traverses lazily) and an
 * inlined `<Rel>` payload (client gets the children inline because the
 * outer request carried `$expand=Rel`).
 *
 * The trait centralises the decision so each entity's resource stays
 * focused on its own JSON shape. The controller threads the planner's
 * resolved expanded set in via {@see expanded()}; the trait helpers read
 * `$this->expandedRelations` and decide per call.
 *
 * Trait + per-resource composition is preferred over an abstract base
 * class because each Resource extends Laravel's JsonResource directly and
 * we cannot reroute that inheritance without disrupting Laravel's
 * collection-of-resources machinery.
 */
trait EmitsExpandedRelations
{
    /**
     * Top-level navigation property names this resource should inline.
     *
     * @var list<string>
     */
    private array $expandedRelations = [];

    /**
     * Nested-`$select` subtree that applies to THIS resource's expanded
     * children — a map of `OGC-navigation-name => {select, children}`.
     *
     * `null` marks a top-level resource: it has not been threaded a subtree,
     * so it reads the root projection tree from the request. A non-null value
     * (including the empty array) marks a resource inlined as an expanded
     * child: it uses the subtree its parent handed down and must NOT fall
     * back to the request root.
     *
     * Typed loosely (`array<string, mixed>`) because the node shape is
     * recursive — `children` holds another map of the same shape, which a
     * PHP array-shape annotation cannot express. Nodes are narrowed
     * defensively at read time in {@see self::nestedSelectionNode()}.
     *
     * @var array<string, mixed>|null
     */
    private ?array $nestedSelectionChildren = null;

    /**
     * Fluent setter — a parent resource hands an inlined child its own
     * nested-`$select` subtree so the child projects its grandchildren.
     *
     * @param array<string, mixed> $children
     */
    public function nestedSelectionContext(array $children): static
    {
        $this->nestedSelectionChildren = $children;

        return $this;
    }

    /**
     * Fluent setter — pass the planner's resolved expanded relation list
     * before calling `toArray()` so the navigation-property switches see
     * the right context.
     *
     * @param list<string> $expanded
     */
    public function expanded(array $expanded): static
    {
        $this->expandedRelations = $expanded;

        return $this;
    }

    /**
     * Emit either `<Rel>@iot.navigationLink` (default) or `<Rel>` as the
     * inlined child collection (when the request expanded it).
     *
     * @param array<string, mixed> $payload
     * @param callable(): string $navigationLink
     * @param callable(): array<int, array<string, mixed>> $inlinedItems
     * @return array<string, mixed>
     */
    private function emitNavigationOrExpanded(
        array $payload,
        string $navigationName,
        callable $navigationLink,
        callable $inlinedItems,
    ): array {
        if (in_array($navigationName, $this->expandedRelations, true)) {
            // OGC 15-078r6 § 9.4.3 / OData JSON: an inline-expanded
            // collection navigation is serialised as a bare JSON array, not
            // the top-level `{ "@iot.count": N, "value": [...] }` envelope
            // (that envelope is only for the response's own top-level
            // collection). Matches the reference implementation;
            // spec-following clients broke on the wrapper.
            $payload[$navigationName] = $inlinedItems();

            // Inline count is opt-in via nested `$count=true`; the planner
            // wires a filter-respecting `withCount` whose `{relation}_count`
            // attribute we surface here as the adjacent `<Rel>@iot.count`
            // annotation (OData JSON inline-count spelling).
            $count = $this->inlineCountFor($navigationName);
            if ($count !== null) {
                $payload[$navigationName.'@iot.count'] = $count;
            }

            return $payload;
        }

        $payload[$navigationName.'@iot.navigationLink'] = $navigationLink();

        return $payload;
    }

    /**
     * Emit a singleton navigation property — Datastream(N)/Thing,
     * Observation(N)/Datastream etc. The expanded form replaces the
     * `<Rel>@iot.navigationLink` with the inlined entity payload (or
     * literal `null` when the relation is empty).
     *
     * @param array<string, mixed> $payload
     * @param callable(): string $navigationLink
     * @param callable(): (array<string, mixed>|null) $inlinedEntity
     * @return array<string, mixed>
     */
    private function emitSingletonNavigationOrExpanded(
        array $payload,
        string $navigationName,
        callable $navigationLink,
        callable $inlinedEntity,
    ): array {
        if (in_array($navigationName, $this->expandedRelations, true)) {
            $payload[$navigationName] = $inlinedEntity();

            return $payload;
        }

        $payload[$navigationName.'@iot.navigationLink'] = $navigationLink();

        return $payload;
    }

    /**
     * Convert a loaded HasMany / BelongsToMany relation into a list of
     * resource-shaped arrays. Returns an empty list when the relation is
     * not loaded — the planner's `with()` always loads on success, so
     * "not loaded" only happens when the planner short-circuited.
     *
     * @param class-string<JsonResource> $resourceClass
     * @return list<array<string, mixed>>
     */
    private function inlineHasMany(Request $request, Model $parent, string $relation, string $resourceClass): array
    {
        if (! $parent->relationLoaded($relation)) {
            return [];
        }

        /** @var Collection<int, Model> $rows */
        $rows = $parent->getRelation($relation);

        $items = [];
        foreach ($rows as $row) {
            $resource = new $resourceClass($row);
            $this->prepareInlinedChild($resource, $request, $parent, $row, $relation);
            /** @var array<string, mixed>|Arrayable<string, mixed>|JsonSerializable $payload */
            $payload = $resource->toArray($request);
            // reason: JsonResource::toArray() declares the union
            // `array|Arrayable|JsonSerializable` for SPI extensibility, but
            // every STA Resource (including this trait's host) returns a
            // pure `array<string, mixed>`. Normalise here so the typed
            // return holds across PHPStan level max.
            $items[] = is_array($payload) ? $payload : [];
        }

        return $items;
    }

    /**
     * BelongsToMany variant — same behaviour as inlineHasMany, kept
     * separate so call sites read clearly.
     *
     * @param class-string<JsonResource> $resourceClass
     * @return list<array<string, mixed>>
     */
    private function inlineBelongsToMany(Request $request, Model $parent, string $relation, string $resourceClass): array
    {
        return $this->inlineHasMany($request, $parent, $relation, $resourceClass);
    }

    /**
     * Inline a singleton (BelongsTo / HasOne) navigation. Returns null
     * when the relation is empty.
     *
     * @param class-string<JsonResource> $resourceClass
     * @return array<string, mixed>|null
     */
    private function inlineSingleton(Request $request, Model $parent, string $relation, string $resourceClass): ?array
    {
        if (! $parent->relationLoaded($relation)) {
            return null;
        }

        $related = $parent->getRelation($relation);
        if (! $related instanceof Model) {
            return null;
        }

        $resource = new $resourceClass($related);
        $this->prepareInlinedChild($resource, $request, $parent, $related, $relation);

        /** @var array<string, mixed>|Arrayable<string, mixed>|JsonSerializable $payload */
        $payload = $resource->toArray($request);

        // reason: same normalisation as inlineHasMany — JsonResource::toArray
        // is widely typed but every STA Resource returns an array.
        return is_array($payload) ? $payload : null;
    }

    /**
     * Wire an inlined child resource with the context it needs before its
     * `toArray()` runs: the set of its own loaded relations (so nested
     * expansions inline), the nested-`$select` subtree for its grandchildren,
     * and — when this expansion was scoped by an inner `$select` — the
     * child's own projection list.
     *
     * @param JsonResource $resource The freshly-constructed child resource.
     * @param Model $parent The host model whose relation was inlined.
     * @param Model $child The loaded related row being emitted.
     * @param string $relation The Eloquent relation method that was loaded.
     */
    private function prepareInlinedChild(JsonResource $resource, Request $request, Model $parent, Model $child, string $relation): void
    {
        $navName = $this->navigationNameForRelation($parent, $relation);
        $node = $this->nestedSelectionNode($this->nestedSelectionMap($request), $navName);

        if (in_array(EmitsExpandedRelations::class, class_uses_recursive($resource), true)) {
            // reason: surface the child's loaded relations + its own nested
            // subtree so nested expansions inline AND project correctly. The
            // planner wired the nested with() chain and resolved the subtree
            // at plan time; we thread both into the inner resource here.
            /** @phpstan-ignore-next-line — trait composition covers this */
            $resource->expanded($this->discoverLoadedRelations($child));
            /** @phpstan-ignore-next-line — trait composition covers this */
            $resource->nestedSelectionContext($node['children']);
        }

        // A non-empty nested `$select` scopes this expanded child's payload
        // (OGC § 9.4.3 + § 9.4.4). An empty list means the client did not
        // scope this expansion — leave the child's full payload intact.
        if ($node['select'] !== [] && in_array(EmitsSelectedProperties::class, class_uses_recursive($resource), true)) {
            /** @phpstan-ignore-next-line — trait composition covers this */
            $resource->selected($node['select']);
        }
    }

    /**
     * Reverse the host entity's `odataExpandableRelations()` map: given the
     * Eloquent relation method the inline helper loaded, recover the OGC
     * navigation property name that keys the nested-selection tree. Returns
     * null when the host is not expandable or the method is unmapped
     * (defensive — the inline helpers only run for mapped relations).
     */
    private function navigationNameForRelation(Model $parent, string $relationMethod): ?string
    {
        if (! is_subclass_of($parent::class, OdataExpandableEntity::class)) {
            return null;
        }

        $name = array_search($relationMethod, $parent::class::odataExpandableRelations(), true);

        return is_string($name) ? $name : null;
    }

    /**
     * The nested-selection subtree that applies to this resource's own
     * children: the subtree handed down by a parent (for an inlined child),
     * or the request's root projection tree (for a top-level resource). See
     * {@see self::$nestedSelectionChildren}.
     *
     * @return array<string, mixed>
     */
    private function nestedSelectionMap(Request $request): array
    {
        if ($this->nestedSelectionChildren !== null) {
            return $this->nestedSelectionChildren;
        }

        $root = $request->attributes->get(ODataRequestAttributes::EXPAND_SELECTION, []);
        if (! is_array($root)) {
            return [];
        }

        /** @var array<string, mixed> $root */
        return $root;
    }

    /**
     * Defensively narrow one node of the nested-selection tree. The tree
     * originates from the planner but is stored through a mixed-typed request
     * attribute, so the shape is re-validated here rather than trusted.
     *
     * @param array<string, mixed> $map
     * @return array{select: list<string>, children: array<string, mixed>}
     */
    private function nestedSelectionNode(array $map, ?string $navName): array
    {
        $raw = $navName !== null ? ($map[$navName] ?? null) : null;
        if (! is_array($raw)) {
            return ['select' => [], 'children' => []];
        }

        $rawSelect = $raw['select'] ?? [];
        $select = is_array($rawSelect)
            ? array_values(array_filter($rawSelect, is_string(...)))
            : [];

        $rawChildren = $raw['children'] ?? [];
        /** @var array<string, mixed> $children */
        $children = is_array($rawChildren) ? $rawChildren : [];

        return ['select' => $select, 'children' => $children];
    }

    /**
     * For a child model, discover which of its own OGC navigation
     * properties were loaded by the planner's nested `with()` calls. The
     * planner's recursion already wired the chain at plan time; here we
     * surface those names so the child resource emits inline payloads.
     *
     * @return list<string>
     */
    private function discoverLoadedRelations(Model $model): array
    {
        if (! is_subclass_of($model::class, OdataExpandableEntity::class)) {
            return [];
        }

        // PHPStan narrows `$model::class` to `class-string<Model & OdataExpandableEntity>`
        // after the is_subclass_of guard — no extra @var needed.
        $map = $model::class::odataExpandableRelations();
        $loaded = [];
        foreach ($map as $navigationName => $relationMethod) {
            if ($model->relationLoaded($relationMethod)) {
                $loaded[] = $navigationName;
            }
        }

        return $loaded;
    }

    /**
     * Read the inline count for an expanded to-many navigation, or null when
     * the client did not request it. `$count=true` inside `$expand` makes the
     * `ExpandPlanner` attach a `{relation}_count` aggregate; an absent
     * aggregate → no `<Rel>@iot.count` annotation, matching the reference server's
     * emit-on-request policy.
     */
    private function inlineCountFor(string $navigationName): ?int
    {
        $model = $this->resource;
        if (! $model instanceof Model) {
            return null;
        }
        if (! is_subclass_of($model::class, OdataExpandableEntity::class)) {
            return null;
        }

        $relationMethod = $model::class::odataExpandableRelations()[$navigationName] ?? null;
        if ($relationMethod === null) {
            return null;
        }

        $value = $model->getAttribute(Str::snake($relationMethod).'_count');

        return is_numeric($value) ? (int) $value : null;
    }
}
