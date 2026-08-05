<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

use Closure;
use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\ExpandItem;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Node;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\OrderByItem;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\OrderByList;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\SelectList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;

/**
 * Walks a parsed `$expand` AST against an Eloquent query builder and
 * translates each expand item into Eloquent `with()` directives. Inner
 * `$filter`, `$top`, `$skip`, `$count` and nested `$expand` options are
 * applied to the eager-load closure so they only affect the expanded
 * relation, not the outer query.
 *
 * Spec reference: OGC 15-078r6 § 9.4.3 (expand semantics + inner options).
 *
 * Per ADR-0013 (STA-010b subsequent revisions) the planner is the only
 * surface that touches the entity's expandable navigation map; user-
 * supplied navigation names are validated against
 * `OdataExpandableEntity::odataExpandableRelations()` before any Eloquent
 * call is made (RULES.md R5.4). Unknown navigations throw STA-400 with
 * `target: $expand`.
 *
 * Depth limit: `sensorthings.odata.expand_max_depth` (default 2). Deeper
 * expansion throws STA-400 with the offending path + the limit. This is
 * defence-in-depth against deeply-nested requests that compose into
 * expensive queries on the hypertable.
 *
 * Side-effect of {@see plan()}: the list of resolved expanded relations
 * (their OGC PascalCase navigation property names) is recorded in
 * {@see expanded()} so resources can switch their navigation-link emission
 * from `<Rel>@iot.navigationLink` to inlined `<Rel>` payloads at the top
 * level. Nested-level expansions don't affect the top-level resource
 * shape — Eloquent's eager-load handles them, and resources see them
 * through the loaded relation accessors.
 */
final class ExpandPlanner
{
    /**
     * Top-level navigation property names that were successfully wired into
     * the outer builder. Used by the controller to thread the "expanded"
     * context into the resource layer so it can emit inlined relations
     * instead of navigation links. Nested expansions are not surfaced here
     * — the resource still inspects `$model->relationLoaded()` for those.
     *
     * @var list<string>
     */
    private array $expandedTopLevel = [];

    /**
     * Per-navigation nested `$select` projection tree, keyed by OGC
     * PascalCase navigation property name. Each node carries the resolved
     * (validated + expand-implied) list of OGC property names the expanded
     * child should keep, plus the recursively-nested tree for its own
     * expansions. Consumed by {@see \Collaborall\TestbedSensordataServer\Http\Resources\EmitsExpandedRelations}
     * to project inlined children. An empty `select` means the client did
     * not scope this expansion — the child emits its full payload.
     *
     * @var array<string, array{select: list<string>, children: array<string, mixed>}>
     */
    private array $nestedSelection = [];

    public function __construct(
        private readonly int $maxDepth,
        private readonly int $defaultTop,
    ) {}

    /**
     * @return list<string>
     */
    public function expanded(): array
    {
        return $this->expandedTopLevel;
    }

    /**
     * The resolved nested-`$select` projection tree. See
     * {@see self::$nestedSelection}.
     *
     * @return array<string, array{select: list<string>, children: array<string, mixed>}>
     */
    public function nestedSelection(): array
    {
        return $this->nestedSelection;
    }

    /**
     * Apply a parsed `$expand` list to the given builder. The builder is
     * mutated in place via `with()` calls; the same builder is returned
     * for fluent composition.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     * @param list<ExpandItem> $items
     * @param class-string<OdataExpandableEntity> $entityClass
     * @return Builder<TModel>
     */
    public function plan(Builder $builder, array $items, string $entityClass): Builder
    {
        // Two-phase: validate the entire AST eagerly (depth limit, unknown
        // navigations, unsupported nested options) BEFORE registering any
        // eager-load closures. Doing the recursion at plan-time means
        // a STA-400 lands synchronously on the planning call — the failing
        // closure semantics that Eloquent uses for `with()` would
        // otherwise defer the throw until the moment the closure fires.
        foreach ($items as $item) {
            $this->validateItem($item, $entityClass, depth: 1);
        }

        // Flatten the expand AST into Eloquent's dotted-relation `with()`
        // shape. Each path's terminal node carries the inner-options
        // closure; nested options at intermediate levels also need their
        // own closure so their `$top`/`$skip`/`$filter` land on the
        // correct relation. Building the dotted-path map up-front avoids
        // Eloquent's eager-loader quirks around recursive `with()` calls
        // issued from within constraint closures.
        $withMap = [];
        foreach ($items as $item) {
            $head = $item->head();
            $this->flattenExpand($item, $entityClass, prefix: '', accumulator: $withMap);
            $this->expandedTopLevel[] = $head;

            // Top-level `$count=true` → a filter-respecting `withCount` on the
            // outer builder. Nested-level counts are wired inside each
            // relation's eager-load closure (see applyOptionsExceptExpand).
            if (($item->options['count'] ?? false) === true) {
                $this->applyCount($builder, $item, $entityClass);
            }
        }

        $builder->with($withMap);

        // Resolve the nested-`$select` projection tree once the AST has been
        // validated. This runs the SelectProjector against each expanded
        // child entity, so an unknown nested-select property throws STA-400
        // synchronously here — same eager-failure contract as the rest of
        // the planner — rather than surfacing at emission time.
        $this->nestedSelection = $this->buildSelectionTree($items, $entityClass);

        return $builder;
    }

    /**
     * Walk an ExpandItem and write a flat `with(['datastreams' => …,
     * 'datastreams.sensor' => …])` map.
     *
     * @param class-string<OdataExpandableEntity> $entityClass
     * @param array<string, Closure> $accumulator
     */
    private function flattenExpand(ExpandItem $item, string $entityClass, string $prefix, array &$accumulator): void
    {
        $head = $item->head();
        $relations = $entityClass::odataExpandableRelations();
        $relationMethod = $relations[$head];
        // reason: every STA entity that implements OdataExpandableEntity
        // also extends Eloquent's Model — the contract is co-declared on
        // each entity class. validateItem() has already verified the
        // navigation map is well-formed; instantiate to satisfy
        // resolveRelatedClass()'s Model parameter.
        /** @var Model $parent */
        $parent = new $entityClass;
        $relatedClass = $this->resolveRelatedClass($parent, $relationMethod);

        $fullPath = $prefix === '' ? $relationMethod : $prefix.'.'.$relationMethod;

        $self = $this;
        $accumulator[$fullPath] = function (object $query) use ($self, $item): void {
            if (! $query instanceof Builder && ! $query instanceof Relation) {
                return;
            }
            $self->applyOptionsExceptExpand($query, $item);
        };

        if (isset($item->options['expand'])) {
            /** @var list<ExpandItem> $nested */
            $nested = $item->options['expand'];
            foreach ($nested as $child) {
                $this->flattenExpand($child, $relatedClass, $fullPath, $accumulator);
            }
        }
    }

    /**
     * Eager validation pass — walks the expand AST against the entity's
     * allowlist map and the depth limit BEFORE any eager-load closure is
     * registered. Throws STA-400 synchronously on the first invalid
     * navigation / depth breach / unsupported option.
     *
     * @param class-string<OdataExpandableEntity> $entityClass
     */
    private function validateItem(ExpandItem $item, string $entityClass, int $depth): void
    {
        $head = $item->head();
        $relations = $entityClass::odataExpandableRelations();

        if (! array_key_exists($head, $relations)) {
            throw ODataParseException::forExpand(
                "navigation property '{$head}' is not expandable on this entity",
            );
        }

        $options = $item->options;
        // `$select` inside `$expand` is applied by buildSelectionTree() — the
        // projection is an emission-layer concern, so it does not touch the
        // eager-load builder here. `$orderby` on an expanded collection IS
        // applied (STA-010c follow-up): validate its properties against the
        // expanded child's allowlist eagerly so an unknown sort key raises
        // STA-400 synchronously, same as the top-level `$orderby`.
        if (array_key_exists('orderby', $options)) {
            $relationMethod = $relations[$head];
            /** @var Model $parentForOrderBy */
            $parentForOrderBy = new $entityClass;
            /** @var Relation<Model, Model, mixed> $orderByRelation */
            $orderByRelation = $parentForOrderBy->{$relationMethod}();
            $relatedForOrderBy = $orderByRelation->getRelated()::class;
            $this->assertOrderByProperties($options['orderby'], $relatedForOrderBy);
        }

        if (isset($options['expand'])) {
            if ($depth >= $this->maxDepth) {
                throw ODataParseException::forExpand(
                    '$expand depth limit ('.$this->maxDepth.") exceeded at navigation '".$head."'",
                );
            }
            $relationMethod = $relations[$head];
            // reason: instantiating a model directly is the cheapest way to
            // resolve the related class — same approach the
            // QueryBuilderVisitor uses for multi-segment refs. By the time
            // we reach this point the navigation has been validated against
            // the entity's allowlist; the Relation + OdataExpandable
            // contract is the entity's static responsibility (R5.4).
            /** @var Model $parentInstance */
            $parentInstance = new $entityClass;
            /** @var Relation<Model, Model, mixed> $relation */
            $relation = $parentInstance->{$relationMethod}();
            /** @var class-string<OdataExpandableEntity> $relatedClass */
            $relatedClass = $relation->getRelated()::class;
            /** @var list<ExpandItem> $nested */
            $nested = $options['expand'];
            foreach ($nested as $child) {
                $this->validateItem($child, $relatedClass, $depth + 1);
            }
        }
    }

    /**
     * Apply the inner-option closure for one expand item, at the given
     * depth. Recurses for nested `$expand`.
     *
     * @param Builder<Model>|Relation<Model, Model, mixed> $query
     */
    public function applyOptionsExceptExpand(Builder|Relation $query, ExpandItem $item): void
    {
        $options = $item->options;

        // `$select` is not applied to the eager-load builder — it is an
        // emission-layer projection resolved by buildSelectionTree().

        $relatedModel = $query instanceof Relation
            ? $query->getRelated()
            : $query->getModel();

        // Inner `$filter`: reuse the STA-010a visitor against the related
        // entity's allowlist. Nested-filter SQL-injection guarantee
        // inherits the same parameter binding as top-level filter.
        if (isset($options['filter'])) {
            /** @var Node $filterAst */
            $filterAst = $options['filter'];
            $underlyingBuilder = $query instanceof Relation
                ? $query->getQuery()
                : $query;
            $this->applyInnerFilter($underlyingBuilder, $filterAst, $relatedModel);
        }

        // Inner `$orderby` (STA-010c follow-up): sort the expanded collection
        // through the same allowlist-driven OrderByPlanner as the top-level
        // option, so the SQL-injection invariant (R5.5) is preserved.
        if (array_key_exists('orderby', $options)) {
            $underlyingBuilder = $query instanceof Relation
                ? $query->getQuery()
                : $query;
            $this->applyInnerOrderBy($underlyingBuilder, $options['orderby'], $relatedModel);
        }

        $top = $options['top'] ?? $this->defaultTop;
        $query->take($top);
        if (isset($options['skip'])) {
            $query->skip($options['skip']);
        }

        // Nested `$count=true` on an expanded child → a filter-respecting
        // `withCount` on THIS relation's query, so every loaded parent row
        // carries the child's `{relation}_count`. The aggregate belongs to
        // the parent collection, not the child's own (paged) loaded set, so
        // it is wired here rather than in the child's dot-path closure.
        if (isset($options['expand'])) {
            /** @var list<ExpandItem> $nested */
            $nested = $options['expand'];
            $parentClass = $relatedModel::class;
            if (is_subclass_of($parentClass, OdataExpandableEntity::class)) {
                foreach ($nested as $child) {
                    if (($child->options['count'] ?? false) === true) {
                        $this->applyCount($query, $child, $parentClass);
                    }
                }
            }
        }
    }

    /**
     * Wire a filter-respecting `withCount` for a `$count=true` expand item
     * onto the query that loads the item's parent collection, exposing a
     * `{relation}_count` attribute that {@see EmitsExpandedRelations} emits
     * as the adjacent `<Rel>@iot.count` (OData JSON inline-count spelling).
     *
     * Only to-many navigations are counted; a to-one expansion carries no
     * count. The aggregate honours the item's inner `$filter` but ignores
     * `$top`/`$skip` — the OGC/OData inline count is the full matching total,
     * not the size of the (possibly paged) inlined page.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel>|Relation<Model, Model, mixed> $parentQuery
     * @param class-string<OdataExpandableEntity> $parentEntityClass
     */
    private function applyCount(Builder|Relation $parentQuery, ExpandItem $item, string $parentEntityClass): void
    {
        $relationMethod = $parentEntityClass::odataExpandableRelations()[$item->head()];

        /** @var Model $parentInstance */
        $parentInstance = new $parentEntityClass;
        /** @var Relation<Model, Model, mixed> $relation */
        $relation = $parentInstance->{$relationMethod}();
        if (! $relation instanceof HasMany && ! $relation instanceof BelongsToMany) {
            return;
        }

        $alias = Str::snake($relationMethod).'_count';
        $self = $this;
        $parentQuery->withCount([$relationMethod.' as '.$alias => function (object $query) use ($self, $item): void {
            if (! $query instanceof Builder && ! $query instanceof Relation) {
                return;
            }
            if (! isset($item->options['filter'])) {
                return;
            }
            /** @var Node $filterAst */
            $filterAst = $item->options['filter'];
            $underlyingBuilder = $query instanceof Relation ? $query->getQuery() : $query;
            $relatedModel = $query instanceof Relation ? $query->getRelated() : $query->getModel();
            $self->applyInnerFilter($underlyingBuilder, $filterAst, $relatedModel);
        }]);
    }

    /**
     * Apply an inner `$filter` AST against the eager-load builder. Uses
     * the same `QueryBuilderVisitor` chokepoint — same SQL-injection
     * guarantees — just against the related entity's column allowlist.
     *
     * @param Builder<Model> $builder
     */
    private function applyInnerFilter(Builder $builder, Node $ast, Model $relatedModel): void
    {
        $relatedClass = $relatedModel::class;
        if (! is_subclass_of($relatedClass, OdataFilterableEntity::class)) {
            // The package only registers STA entities that implement the
            // filterable contract, so this is a programming error rather
            // than a client one. Translate it to STA-400 anyway so the
            // server never 500s on a parse path.
            throw ODataParseException::forExpand(
                'inner $filter is not supported on this navigation (entity is not OdataFilterable)',
            );
        }

        // PHPStan narrows `$relatedClass` to `class-string<Model & OdataFilterableEntity>`
        // through the is_subclass_of guard above; QueryBuilderVisitor's
        // constructor accepts that intersection.
        new QueryBuilderVisitor($builder, $relatedClass)->apply($ast);
    }

    /**
     * Validate the raw inner-`$orderby` properties against the expanded
     * child's `odataProperties()` allowlist. Runs at plan-time so an unknown
     * sort key raises STA-400 synchronously (same contract as the rest of the
     * planner).
     *
     * @param list<array{property: string, direction: string}> $orderBy
     * @param class-string $relatedClass
     */
    private function assertOrderByProperties(array $orderBy, string $relatedClass): void
    {
        if (! is_subclass_of($relatedClass, OdataFilterableEntity::class)) {
            throw ODataParseException::forExpand(
                'inner $orderby is not supported on this navigation (entity is not OdataFilterable)',
            );
        }

        $allowed = $relatedClass::odataProperties();
        foreach ($orderBy as $item) {
            if (! array_key_exists($item['property'], $allowed)) {
                throw ODataParseException::forExpand(
                    "inner \$orderby property '{$item['property']}' is not orderable on the expanded entity",
                );
            }
        }
    }

    /**
     * Apply an inner `$orderby` to the eager-load builder via the same
     * allowlist-driven {@see OrderByPlanner} the top-level option uses, so
     * the SQL-injection invariant (R5.5) holds identically. The raw parsed
     * pairs are lifted back into an {@see OrderByList} AST for the planner.
     *
     * @param Builder<Model> $builder
     * @param list<array{property: string, direction: string}> $orderBy
     */
    private function applyInnerOrderBy(Builder $builder, array $orderBy, Model $relatedModel): void
    {
        $relatedClass = $relatedModel::class;
        if (! is_subclass_of($relatedClass, OdataFilterableEntity::class)) {
            throw ODataParseException::forExpand(
                'inner $orderby is not supported on this navigation (entity is not OdataFilterable)',
            );
        }

        $items = array_map(
            static fn (array $pair): OrderByItem => new OrderByItem($pair['property'], $pair['direction']),
            $orderBy,
        );

        new OrderByPlanner()->apply($builder, new OrderByList($items), $relatedClass);
    }

    /**
     * Walk the validated `$expand` AST and resolve, per navigation, the
     * nested `$select` projection the expanded child should apply. Reuses
     * {@see SelectProjector} against the resolved child entity so an unknown
     * nested property raises the same STA-400 a top-level `$select` would,
     * and folds in the child's own nested-`$expand` heads (OGC § 9.4.4
     * "$expand implies select"). Recurses so a nested-nested `$select` is
     * resolved too.
     *
     * Runs after {@see validateItem()} has proven every navigation valid, so
     * the `odataExpandableRelations()` lookups here are total.
     *
     * @param list<ExpandItem> $items
     * @param class-string<OdataExpandableEntity> $entityClass
     * @return array<string, array{select: list<string>, children: array<string, mixed>}>
     */
    private function buildSelectionTree(array $items, string $entityClass): array
    {
        $tree = [];
        foreach ($items as $item) {
            $head = $item->head();
            $relationMethod = $entityClass::odataExpandableRelations()[$head];
            /** @var Model $parent */
            $parent = new $entityClass;
            $relatedClass = $this->resolveRelatedClass($parent, $relationMethod);

            /** @var list<ExpandItem> $nestedItems */
            $nestedItems = $item->options['expand'] ?? [];
            $nestedHeads = array_map(static fn (ExpandItem $child): string => $child->head(), $nestedItems);

            $select = [];
            if (isset($item->options['select'])) {
                /** @var list<string> $names */
                $names = $item->options['select'];
                $select = $this->projectNestedSelect($names, $relatedClass, $nestedHeads, $head);
            }

            $tree[$head] = [
                'select' => $select,
                'children' => $this->buildSelectionTree($nestedItems, $relatedClass),
            ];
        }

        return $tree;
    }

    /**
     * Validate + project a nested `$select` against the expanded child
     * entity, returning the OGC property names the child should keep.
     *
     * @param list<string> $names Client-supplied nested `$select` names.
     * @param class-string<OdataExpandableEntity> $relatedClass
     * @param list<string> $expandedRelations Nested-expand heads to fold in.
     * @return list<string>
     */
    private function projectNestedSelect(array $names, string $relatedClass, array $expandedRelations, string $navigationName): array
    {
        if (! is_subclass_of($relatedClass, OdataFilterableEntity::class)) {
            // Every STA navigation target implements the filterable contract
            // (which carries odataSelectableProperties); this guard only
            // trips on a mis-declared entity — a programming error. Translate
            // to STA-400 so the server never 500s on a parse path.
            throw ODataParseException::forExpand(
                "inner \$select is not supported on navigation '{$navigationName}'",
            );
        }

        /** @var class-string<OdataFilterableEntity> $relatedClass */
        return new SelectProjector()->project(new SelectList($names), $relatedClass, $expandedRelations);
    }

    /**
     * Inspect the parent model's relation method to learn the related
     * entity class. {@see validateItem()} has already verified the
     * navigation name against the entity's allowlist and the target's
     * OdataExpandable contract before this is called, so this helper only
     * needs to thread the `class-string<OdataExpandableEntity>` type back
     * to the caller. Any drift between the allowlist and the relation
     * declarations surfaces as a PHP fatal at the `getRelated()` call —
     * acceptable because it indicates a programming error in the entity,
     * not a client one (R5.4 entity-side opt-in is the contract).
     *
     * @return class-string<OdataExpandableEntity>
     */
    private function resolveRelatedClass(Model $parent, string $relationMethod): string
    {
        // reason: PHPStan can't statically prove $parent->{method}() is a
        // Relation through string-method-call syntax; validateItem() has
        // already enforced this invariant, so the assert here is purely
        // for static type narrowing.
        /** @var Relation<Model, Model, mixed> $relation */
        $relation = $parent->{$relationMethod}();
        $relatedClass = $relation->getRelated()::class;

        /** @var class-string<OdataExpandableEntity> $relatedClass */
        return $relatedClass;
    }
}
