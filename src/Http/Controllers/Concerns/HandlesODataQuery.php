<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers\Concerns;

use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\ExpandPlanner;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OrderByPlanner;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Parser;
use Collaborall\TestbedSensordataServer\Services\ODataParser\QueryBuilderVisitor;
use Collaborall\TestbedSensordataServer\Services\ODataParser\SelectProjector;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Centralises OData query option handling for the entity controllers.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3, § 9.4 (the four query options
 * `$filter`, `$expand`, `$select`, `$orderby` — `$top`, `$skip`, `$count`
 * are paginated by the controllers separately).
 *
 * STA-010a wires `$filter` end-to-end through the parser and the visitor.
 * The other three options are accepted at the request layer but rejected
 * with STA-400 pointing at the sub-ticket that will implement them — so
 * clients see a clear deferral message rather than a silent no-op.
 *
 * Trait is preferred over inheritance because the controllers are
 * `final readonly` and inheritance would force them to give up the `final`
 * marker; the trait composes cleanly into each controller's index/forX
 * actions.
 */
trait HandlesODataQuery
{
    /**
     * Request attribute name under which `applyODataQuery` stashes the
     * set of top-level navigation property names the planner resolved.
     * Resources read this via `expandedRelations()` so they can swap the
     * `<Rel>@iot.navigationLink` entries for inlined payloads.
     *
     * reason: the controllers declare `final readonly class`, which
     * forbids the trait from owning mutable instance state. Stashing on
     * the Request keeps the data per-request without changing the
     * controllers' readonly contract.
     */
    private const string EXPANDED_REQUEST_ATTR = '_sta_expanded_relations';

    /**
     * Request attribute under which `applyODataQuery` stashes the
     * projector's resolved list of OGC property names a Resource should
     * keep when emitting. Empty list (the default) means no `$select` was
     * supplied; non-empty list means projection is active. Resources read
     * it back via `selectedProperties()` and pass it to the Resource /
     * Collection via `selected(...)` (sibling of `expanded(...)`).
     *
     * Same readonly-controller rationale as the expand attribute — the
     * trait can't own mutable state because the consumers are
     * `final readonly class`.
     */
    private const string SELECTED_REQUEST_ATTR = '_sta_selected_properties';

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<TModel> $query
     * @param class-string<OdataFilterableEntity> $entityClass
     * @return Builder<TModel>
     */
    protected function applyODataQuery(Builder $query, Request $request, string $entityClass): Builder
    {
        $request->attributes->set(self::EXPANDED_REQUEST_ATTR, []);
        $request->attributes->set(self::SELECTED_REQUEST_ATTR, []);
        // Nested-`$select` projection tree (STA-010c). Read back by the
        // EmitsExpandedRelations trait when it inlines expanded children, so
        // each child's payload is projected to its own `$expand(...)`-scoped
        // `$select`. Defaults to an empty tree (no nested projection).
        $request->attributes->set(ODataRequestAttributes::EXPAND_SELECTION, []);

        $filter = $request->query('$filter');
        if (is_string($filter) && $filter !== '') {
            $ast = new Parser($filter)->parse();
            new QueryBuilderVisitor($query, $entityClass)->apply($ast);
        } elseif ($filter !== null && $filter !== '') {
            throw ODataParseException::forFilter(
                'value must be a single string',
                position: 1,
            );
        }

        $expand = $request->query('$expand');
        if (is_string($expand) && $expand !== '') {
            if (! is_subclass_of($entityClass, OdataExpandableEntity::class)) {
                throw ODataParseException::forExpand(
                    'entity does not support $expand',
                );
            }
            /** @var class-string<OdataExpandableEntity> $expandableClass */
            $expandableClass = $entityClass;
            $items = Parser::parseExpand($expand);
            $planner = $this->makeExpandPlanner();
            $planner->plan($query, $items, $expandableClass);
            $request->attributes->set(self::EXPANDED_REQUEST_ATTR, $planner->expanded());
            $request->attributes->set(ODataRequestAttributes::EXPAND_SELECTION, $planner->nestedSelection());
        } elseif ($expand !== null && $expand !== '') {
            throw ODataParseException::forExpand(
                'value must be a single string',
                position: 1,
            );
        }

        // Lifecycle order per ADR-0013 (STA-010c Subsequent Revisions):
        // $filter → $expand → $select + $orderby → paging. $select runs
        // after $expand so the projector can include inlined navigations
        // in the emission set per OGC § 9.4.4. $orderby runs against the
        // outer query only (inner expanded collections keep their planner
        // defaults).

        $select = $request->query('$select');
        if (is_string($select) && $select !== '') {
            $list = Parser::parseSelect($select);
            $expanded = $this->expandedRelations($request);
            $projector = new SelectProjector;
            $keep = $projector->project($list, $entityClass, $expanded);
            $request->attributes->set(self::SELECTED_REQUEST_ATTR, $keep);
        } elseif ($select !== null && $select !== '') {
            throw ODataParseException::forSelect(
                'value must be a single string',
                position: 1,
            );
        }

        $orderby = $request->query('$orderby');
        if (is_string($orderby) && $orderby !== '') {
            $list = Parser::parseOrderBy($orderby);
            new OrderByPlanner()->apply($query, $list, $entityClass);
        } elseif ($orderby !== null && $orderby !== '') {
            throw ODataParseException::forOrderBy(
                'value must be a single string',
                position: 1,
            );
        }

        return $query;
    }

    /**
     * `true` when the request supplied a non-empty `$orderby` — callers
     * use this to skip their default ORDER BY (e.g. `orderBy('id')`) so
     * client-supplied sort keys are not overridden. The check is
     * deliberately syntactic — value validation happens inside
     * `applyODataQuery`, which has already raised STA-400 by the time
     * this returns `true` for a malformed input.
     */
    protected function hasClientOrderBy(Request $request): bool
    {
        $raw = $request->query('$orderby');

        return is_string($raw) && $raw !== '';
    }

    /**
     * Apply the controller's default ORDER BY on the given column unless
     * the client supplied `$orderby` — in which case the planner has
     * already ordered the query and the default would be a secondary key
     * that overrides nothing but clutters the SQL plan. Returns the same
     * builder for fluent composition.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<TModel> $query
     * @return Builder<TModel>
     */
    protected function applyDefaultOrderBy(Builder $query, Request $request, string $column): Builder
    {
        if ($this->hasClientOrderBy($request)) {
            return $query;
        }

        return $query->orderBy($column);
    }

    /**
     * Resolve the effective `$count` decision for a collection response.
     *
     * OGC 15-078r6 § 9.3.2.9 defines the query option `$count=true|false`.
     * The spec default is `false`; this package historically always emitted
     * `@iot.count` (a documented deviation — see OGC-COMPLIANCE.md) and many
     * clients depend on that. To reconcile the two without a breaking wire
     * change we keep emitting the count by default but honour an EXPLICIT
     * `$count=false`, which suppresses both the emission AND the expensive
     * `COUNT(*)` — the win that matters on the Observations hypertable.
     *
     * Returns `true` when the count should be computed and emitted, `false`
     * when the client explicitly opted out. Invalid values raise STA-400.
     */
    protected function shouldCount(Request $request): bool
    {
        $raw = $request->query('$count');

        if ($raw === null || $raw === '') {
            return true;
        }

        if (! is_string($raw)) {
            throw BadRequestException::invalidQuery(
                "Query option '\$count' must be 'true' or 'false'.",
                target: '$count',
            );
        }

        $normalised = strtolower($raw);
        if ($normalised === 'true') {
            return true;
        }
        if ($normalised === 'false') {
            return false;
        }

        throw BadRequestException::invalidQuery(
            "Query option '\$count' must be 'true' or 'false'.",
            target: '$count',
        );
    }

    /**
     * Compute the collection total honouring `$count`. Returns the row count
     * when the client wants it (or defaulted in), or `null` when `$count=false`
     * — in which case no `COUNT(*)` is executed and the caller must derive the
     * next-link from a `LIMIT $top + 1` probe instead of the total.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<TModel> $countQuery A clone of the filtered base query.
     */
    protected function resolveCount(Request $request, Builder $countQuery): ?int
    {
        if (! $this->shouldCount($request)) {
            return null;
        }

        return (int) $countQuery->count();
    }

    /**
     * @return list<string>
     */
    protected function expandedRelations(Request $request): array
    {
        $value = $request->attributes->get(self::EXPANDED_REQUEST_ATTR, []);
        if (! is_array($value)) {
            return [];
        }

        /** @var list<string> $list */
        $list = array_values(array_filter($value, is_string(...)));

        return $list;
    }

    /**
     * Resolved `$select` projection list — the OGC property names the
     * Resource should keep when emitting. Empty list means no `$select`
     * was supplied; the Resource should emit its full default payload.
     *
     * @return list<string>
     */
    protected function selectedProperties(Request $request): array
    {
        $value = $request->attributes->get(self::SELECTED_REQUEST_ATTR, []);
        if (! is_array($value)) {
            return [];
        }

        /** @var list<string> $list */
        $list = array_values(array_filter($value, is_string(...)));

        return $list;
    }

    private function makeExpandPlanner(): ExpandPlanner
    {
        // reason: read the depth + default-top from the host config so a
        // deployment can tune them without recompiling. Fall back to the
        // package defaults if the host strips the keys.
        $config = app(Repository::class);
        $depthRaw = $config->get('sensorthings.odata.expand_max_depth', 2);
        $topRaw = $config->get('sensorthings.odata.expand_default_top', 100);

        $depth = is_int($depthRaw) && $depthRaw > 0 ? $depthRaw : 2;
        $defaultTop = is_int($topRaw) && $topRaw > 0 ? $topRaw : 100;

        return new ExpandPlanner($depth, $defaultTop);
    }

    /**
     * Carry through any caller-supplied OData option into the OGC
     * `@iot.nextLink` URL so the next page applies the same options without
     * the client having to re-append them. STA-010c added `$select` and
     * `$orderby` to the carried-through set.
     *
     * @param array<string, int|string> $paging
     * @return array<string, int|string>
     */
    protected function mergeODataIntoPaging(Request $request, array $paging): array
    {
        $filter = $request->query('$filter');
        if (is_string($filter) && $filter !== '') {
            $paging['$filter'] = $filter;
        }
        $expand = $request->query('$expand');
        if (is_string($expand) && $expand !== '') {
            $paging['$expand'] = $expand;
        }
        $select = $request->query('$select');
        if (is_string($select) && $select !== '') {
            $paging['$select'] = $select;
        }
        $orderby = $request->query('$orderby');
        if (is_string($orderby) && $orderby !== '') {
            $paging['$orderby'] = $orderby;
        }

        return $paging;
    }
}
