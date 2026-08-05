<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use InvalidArgumentException;

/**
 * One element of an `$expand` list — a single navigation property reference
 * plus the optional parenthesised inner options that scope the expansion.
 *
 * Spec reference: OGC 15-078r6 § 9.4.3 + OData v4 `$expand` ABNF.
 *
 * The `path` carries one or more PascalCase navigation property names
 * (multi-segment paths like `Things/Datastreams` parse cleanly here even
 * though STA-010b only resolves single-segment navigations against the
 * directly-expanded entity — multi-segment expand is a STA-010c follow-up).
 * The `options` map holds the inner `$filter`, `$top`, `$skip`, `$count` and
 * nested `$expand` AST values; absent keys mean "client did not supply this
 * option, planner falls back to defaults".
 *
 * Per ADR-0013 the nodes are NOT visited by {@see NodeVisitor} — `$expand`
 * is planned (via {@see ExpandPlanner}), not interpreted as a boolean
 * expression. The AST shape only needs to be walkable.
 */
final readonly class ExpandItem
{
    /**
     * @param list<string> $path PascalCase navigation property segments, e.g. ['Datastreams'].
     * @param array{filter?: Node, top?: int, skip?: int, count?: bool, expand?: list<self>, select?: list<string>, orderby?: list<array{property: string, direction: string}>} $options
     */
    public function __construct(
        public array $path,
        public array $options = [],
    ) {
        if ($path === []) {
            throw new InvalidArgumentException('ExpandItem requires at least one path segment.');
        }
        foreach ($path as $segment) {
            if ($segment === '') {
                throw new InvalidArgumentException('ExpandItem path segments must be non-empty.');
            }
        }
    }

    /**
     * Convenience — the leading segment, which is the navigation property
     * name the planner resolves against the entity's
     * `odataExpandableRelations()` map.
     */
    public function head(): string
    {
        return $this->path[0];
    }
}
