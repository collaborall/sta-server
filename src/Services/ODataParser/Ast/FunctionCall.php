<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use Collaborall\TestbedSensordataServer\Services\ODataParser\NodeVisitor;
use InvalidArgumentException;

/**
 * A function-call node in an OData `$filter` AST.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.5 (Geospatial functions) and
 * § 9.3.3.5.1 (built-in string functions). The parser recognises the
 * geospatial subset of OData v4 canonical functions plus the LIKE-based
 * string predicates. Two shapes exist:
 *
 *  - Boolean predicates — `geo.intersects(<geomProp>, <geoLiteral>)`,
 *    `st_within(...)`, `st_intersects(...)`, and the string predicates
 *    `substringof(<needle>, <prop>)`, `startswith(<prop>, <needle>)`,
 *    `endswith(<prop>, <needle>)`, `contains(<prop>, <needle>)`. These stand
 *    alone as a boolean `$filter` primary.
 *  - Scalar functions — `geo.distance(<geomProp>, <geoLiteral>)` returns a
 *    number and is only meaningful inside a comparison, e.g.
 *    `geo.distance(location, geography'POINT(...)') lt 1000`.
 *
 * The node carries the canonical (lower-cased) function name and the raw
 * argument list. The visitor validates arity + argument types and rejects
 * anything else with STA-400 — the constructor only guards the name against
 * the known allowlist so an unknown function never reaches the visitor.
 */
final readonly class FunctionCall extends Node
{
    public const string FN_GEO_INTERSECTS = 'geo.intersects';

    public const string FN_ST_INTERSECTS = 'st_intersects';

    public const string FN_ST_WITHIN = 'st_within';

    public const string FN_GEO_DISTANCE = 'geo.distance';

    public const string FN_SUBSTRINGOF = 'substringof';

    public const string FN_STARTSWITH = 'startswith';

    public const string FN_ENDSWITH = 'endswith';

    public const string FN_CONTAINS = 'contains';

    /**
     * String-predicate function names (OGC 15-078r6 § 9.3.3.5.1). Each maps to
     * a case-sensitive SQL `LIKE` in the visitor. Kept as a named subset so
     * the visitor can branch string vs. geo without re-listing the names.
     *
     * @var list<string>
     */
    public const array STRING_FUNCTIONS = [
        self::FN_SUBSTRINGOF,
        self::FN_STARTSWITH,
        self::FN_ENDSWITH,
        self::FN_CONTAINS,
    ];

    /**
     * Function names that evaluate to a boolean predicate — valid as a
     * standalone `$filter` primary.
     *
     * @var list<string>
     */
    public const array BOOLEAN_FUNCTIONS = [
        self::FN_GEO_INTERSECTS,
        self::FN_ST_INTERSECTS,
        self::FN_ST_WITHIN,
        self::FN_SUBSTRINGOF,
        self::FN_STARTSWITH,
        self::FN_ENDSWITH,
        self::FN_CONTAINS,
    ];

    /**
     * Function names that evaluate to a scalar — valid only as an operand of
     * a comparison.
     *
     * @var list<string>
     */
    public const array SCALAR_FUNCTIONS = [
        self::FN_GEO_DISTANCE,
    ];

    /**
     * @param list<Node> $arguments
     */
    public function __construct(
        public string $name,
        public array $arguments,
    ) {
        $known = array_merge(self::BOOLEAN_FUNCTIONS, self::SCALAR_FUNCTIONS);
        if (! in_array($name, $known, true)) {
            throw new InvalidArgumentException("Unknown filter function: {$name}");
        }
    }

    public function isBoolean(): bool
    {
        return in_array($this->name, self::BOOLEAN_FUNCTIONS, true);
    }

    public function isScalar(): bool
    {
        return in_array($this->name, self::SCALAR_FUNCTIONS, true);
    }

    public function isStringPredicate(): bool
    {
        return in_array($this->name, self::STRING_FUNCTIONS, true);
    }

    public function accept(NodeVisitor $visitor): mixed
    {
        return $visitor->visitFunctionCall($this);
    }
}
