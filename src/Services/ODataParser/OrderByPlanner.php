<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\OrderByList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Applies a parsed `$orderby` against an Eloquent builder.
 *
 * Spec reference: OGC 15-078r6 § 9.4.5. The planner resolves each
 * `<property>` against the entity's `odataProperties()` allowlist — the
 * same map STA-010a's `QueryBuilderVisitor` uses for `$filter`. Reusing the
 * allowlist keeps per-entity OData exposure visible in one place; unknown
 * properties throw STA-400 with `target: $orderby` before any
 * `$builder->orderBy()` call is made.
 *
 * Per RULES.md R5.5 the planner emits parameter-safe `orderBy($column,
 * $direction)` calls only — `$column` is resolved through the entity-owned
 * allowlist values (never user input) and `$direction` is one of the two
 * literal strings `'asc'` / `'desc'` validated by the parser. No string
 * concatenation of user input into SQL.
 *
 * Multiple sort keys apply in declaration order (`$orderby=name asc, id
 * desc` → `ORDER BY name ASC, id DESC`).
 */
final readonly class OrderByPlanner
{
    /**
     * Apply the parsed orderby list against the given builder. The builder
     * is mutated in place via `orderBy()` calls; the same builder is
     * returned for fluent composition.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $builder
     * @param class-string<OdataFilterableEntity> $entityClass
     * @return Builder<TModel>
     */
    public function apply(Builder $builder, OrderByList $list, string $entityClass): Builder
    {
        $allowed = $entityClass::odataProperties();

        foreach ($list->items as $item) {
            if (! array_key_exists($item->property, $allowed)) {
                throw ODataParseException::forOrderBy(
                    "unknown property '{$item->property}' on the requested entity",
                );
            }

            // Allowlist values are hard-coded DB column names baked into
            // the entity source (RULES.md R5.5 invariant). User input
            // never reaches `$column`; direction is one of two literal
            // strings validated by the parser. This is the load-bearing
            // SQL-injection guarantee for `$orderby`.
            $column = $allowed[$item->property];
            $builder->orderBy($column, $item->direction);
        }

        return $builder;
    }
}
