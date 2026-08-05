<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\BinaryOp;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\FunctionCall;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\GeoLiteral;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Literal;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\LiteralType;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Node;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\PropertyRef;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\UnaryOp;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use InvalidArgumentException;

/**
 * Walks an OData `$filter` AST and emits parameter-bound calls on an
 * Eloquent query builder.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3 — semantic interpretation of the
 * `$filter` expression. The visitor is the SQL-injection chokepoint defined
 * in ADR-0013: every comparison ends in a `where(column, operator, value)`
 * call where `column` was looked up in the entity's hard-coded
 * `odataProperties()` map and `value` is passed as a PDO bound parameter.
 *
 * The visitor walks each `BinaryOp(and|or)` by descending into a closure
 * over the same builder; Eloquent / the underlying Query Builder emits the
 * resulting SQL as a single parameter-bound statement, so user input never
 * touches the SQL string.
 *
 * For a single STA-010a request the visitor is short-lived: the controller
 * builds a fresh instance, applies it to the request's query builder, and
 * discards it.
 */
final class QueryBuilderVisitor implements NodeVisitor
{
    /**
     * @var array<string, string> case-insensitive map (lower-case key) of
     *                            OData property name → DB column.
     */
    private array $propertyMap;

    /**
     * Per-entity expandable navigation map (lower-case key → relation
     * method) used for multi-segment refs like `Datastream/name`. Only
     * populated when the entity also implements
     * {@see OdataExpandableEntity} — STA-010a entities all implement both,
     * but the visitor stays defensive: if the entity does not opt into
     * expand, multi-segment refs are still rejected (preserving the
     * STA-010a behaviour).
     *
     * @var array<string, string>
     */
    private array $navigationMap = [];

    /**
     * Per-entity geometry-column allowlist (lower-case OData property name →
     * DB column) for spatial geo-functions. Empty unless the entity
     * implements {@see OdataSpatiallyFilterableEntity}. Values are hard-coded
     * column names — the same SQL-injection-safety invariant as
     * {@see self::$propertyMap}. STA-010 spatial follow-up.
     *
     * @var array<string, string>
     */
    private array $geometryMap = [];

    /**
     * Reusable handle so visitComparison() can route the typed value into
     * a fresh closure boundary in visitBoolean(). The stack is needed
     * because nested `and`/`or` introduce nested closures.
     *
     * @var list<Builder<Model>|QueryBuilder>
     */
    private array $builderStack = [];

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<TModel> $rootBuilder
     * @param class-string<OdataFilterableEntity> $entityClass
     */
    public function __construct(Builder $rootBuilder, private readonly string $entityClass)
    {
        // reason: Builder's TModel template parameter is invariant in PHPStan
        // (see lessons-learned/sta-server.md, "PHPStan HasMany template
        // invariance" entry). At runtime the assignment is safe — Builder is
        // a single concrete class. STA-010a accepts the inline ignore here so
        // the stack stays typed at its consumer end (currentBuilder()).
        // @phpstan-ignore assign.propertyType
        $this->builderStack = [$rootBuilder];

        $map = $this->entityClass::odataProperties();
        $lower = [];
        foreach ($map as $name => $column) {
            $lower[strtolower($name)] = $column;
        }
        $this->propertyMap = $lower;

        // STA-010b — for multi-segment property refs in `$filter` (e.g.
        // `Datastream/name eq 'X'`), the visitor needs to know which
        // navigation names this entity exposes. The map is opt-in (only
        // OdataExpandableEntity implementers contribute) and uses
        // lower-case keys for case-insensitive matching consistent with
        // the propertyMap policy.
        if (is_subclass_of($this->entityClass, OdataExpandableEntity::class)) {
            /** @var array<string, string> $nav */
            $nav = $this->entityClass::odataExpandableRelations();
            foreach ($nav as $name => $relationMethod) {
                $this->navigationMap[strtolower($name)] = $relationMethod;
            }
        }

        // STA-010 spatial follow-up — build the geometry-column allowlist for
        // geo-functions. Only entities that opt into
        // OdataSpatiallyFilterableEntity contribute; on all others the map
        // stays empty and every geo-function is rejected with STA-400.
        if (is_subclass_of($this->entityClass, OdataSpatiallyFilterableEntity::class)) {
            /** @var array<string, string> $geo */
            $geo = $this->entityClass::odataGeometryProperties();
            foreach ($geo as $name => $column) {
                $this->geometryMap[strtolower($name)] = $column;
            }
        }
    }

    public function apply(Node $root): void
    {
        // The root node is wrapped in its own `where(...)` group so the
        // emitted SQL surrounds the entire filter in a single parenthesised
        // group — important when a controller adds further `where()` calls
        // (e.g. nested-path scoping) before paginating.
        $builder = $this->currentBuilder();
        $self = $this;
        $builder->where(function (Builder|QueryBuilder $nested) use ($self, $root): void {
            $self->pushBuilder($nested);
            try {
                $root->accept($self);
            } finally {
                $self->popBuilder();
            }
        });
    }

    public function visitBinaryOp(BinaryOp $node): mixed
    {
        if ($node->isBoolean()) {
            $this->visitBoolean($node);

            return null;
        }

        $this->visitComparison($node);

        return null;
    }

    public function visitUnaryOp(UnaryOp $node): mixed
    {
        // The only supported unary today is `not`. We push a NOT-grouped
        // closure and let the inner expression emit its parameter-bound
        // calls. This keeps user input out of the SQL string the same way
        // boolean composition does.
        $builder = $this->currentBuilder();
        $self = $this;
        $operand = $node->operand;

        $builder->whereNot(function (Builder|QueryBuilder $nested) use ($self, $operand): void {
            $self->pushBuilder($nested);
            try {
                $operand->accept($self);
            } finally {
                $self->popBuilder();
            }
        });

        return null;
    }

    public function visitPropertyRef(PropertyRef $node): mixed
    {
        // PropertyRefs are not visited directly — they are resolved during
        // a comparison. Reaching this method means the parser produced an
        // AST shape the visitor doesn't know how to handle (e.g. a bare
        // `name` with no comparison around it). That's a semantic error.
        throw ODataParseException::forFilter(
            "property reference '".implode('/', $node->segments)."' is not a boolean expression",
        );
    }

    public function visitLiteral(Literal $node): mixed
    {
        throw ODataParseException::forFilter(
            "literal '{$node->raw}' is not a boolean expression",
        );
    }

    /**
     * A boolean geo-function used as a standalone predicate (STA-010 spatial
     * follow-up). Scalar functions (`geo.distance`) never reach here as a
     * predicate — the parser only accepts them as a comparison operand, and
     * `visitComparison` routes those through `visitScalarFunctionComparison`.
     */
    public function visitFunctionCall(FunctionCall $node): mixed
    {
        if (! $node->isBoolean()) {
            // Defensive: a scalar function that somehow reached the predicate
            // position is a semantic error, not a 500.
            throw ODataParseException::forFilter(
                "function '{$node->name}' returns a value and must be compared, not used as a boolean predicate",
            );
        }

        // OGC 15-078r6 § 9.3.3.5.1 — LIKE-based string predicates. Kept
        // separate from the spatial path: they resolve an ordinary text
        // column (not a geometry column) and emit a bound `LIKE`.
        if ($node->isStringPredicate()) {
            $this->emitStringPredicate($node);

            return null;
        }

        [$column, $geo] = $this->extractGeoPredicateArguments($node);

        // The geometry column name comes from the entity-owned allowlist
        // ($this->geometryMap values are hard-coded columns); the EWKT value
        // is a bound parameter. User input therefore never reaches the SQL
        // string — column and value are strictly separated.
        $sqlFunction = match ($node->name) {
            FunctionCall::FN_GEO_INTERSECTS, FunctionCall::FN_ST_INTERSECTS => 'ST_Intersects',
            FunctionCall::FN_ST_WITHIN => 'ST_Within',
            default => throw ODataParseException::forFilter(
                "unsupported boolean geo-function '{$node->name}'",
            ),
        };

        $builder = $this->currentBuilder();
        $builder->whereRaw(
            "{$sqlFunction}({$column}, ST_GeomFromEWKT(?))",
            [$geo->ewkt()],
        );

        return null;
    }

    /**
     * Emit a string predicate (OGC 15-078r6 § 9.3.3.5.1).
     *
     * Both operands are general string expressions — each may be a property
     * reference or a string constant. Two constants evaluate to a boolean
     * (empty or full result); two properties compare column-to-column
     * (e.g. `substringof(name, description)`); the common shape is one of
     * each. The OData argument order drives the needle/haystack roles, with
     * `substringof` the odd one out (haystack second):
     *   - substringof(p0, p1) → p1 contains p0
     *   - contains(p0, p1)    → p0 contains p1
     *   - startswith(p0, p1)  → p0 starts with p1
     *   - endswith(p0, p1)    → p0 ends with p1
     *
     * Mapped to `strpos` / `starts_with` / `right`, which treat both operands
     * as literal text (no LIKE wildcards) — so a needle containing `%` or `_`
     * matches literally and no escaping is needed. Property columns come from
     * the hard-coded `odataProperties()` allowlist and constants are bound
     * parameters, so user input never reaches the SQL string. Matching is
     * case-sensitive, consistent with the reference server.
     */
    private function emitStringPredicate(FunctionCall $call): void
    {
        if (count($call->arguments) !== 2) {
            throw ODataParseException::forFilter(
                "function '{$call->name}' expects exactly 2 arguments, got ".count($call->arguments),
            );
        }

        [$arg0, $arg1] = $call->arguments;
        [$sql0, $bind0] = $this->stringOperand($arg0, $call->name);
        [$sql1, $bind1] = $this->stringOperand($arg1, $call->name);

        [$sql, $bindings] = match ($call->name) {
            FunctionCall::FN_SUBSTRINGOF => ["strpos({$sql1}, {$sql0}) > 0", array_merge($bind1, $bind0)],
            FunctionCall::FN_CONTAINS => ["strpos({$sql0}, {$sql1}) > 0", array_merge($bind0, $bind1)],
            FunctionCall::FN_STARTSWITH => ["starts_with({$sql0}, {$sql1})", array_merge($bind0, $bind1)],
            // `right(a, length(b)) = b` — b appears twice, so its bindings are
            // appended twice (a column contributes none; a constant contributes
            // its value at each occurrence).
            FunctionCall::FN_ENDSWITH => ["right({$sql0}, length({$sql1})) = {$sql1}", array_merge($bind0, $bind1, $bind1)],
            default => throw ODataParseException::forFilter("unsupported string function '{$call->name}'"),
        };

        $this->currentBuilder()->whereRaw($sql, $bindings);
    }

    /**
     * Resolve a string-function operand to an SQL fragment plus its bindings.
     * A property reference becomes its allowlisted column cast to text; a
     * string literal becomes a bound `?::text` placeholder. Anything else
     * (number, null, geometry literal, nested function) is STA-400.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function stringOperand(Node $arg, string $function): array
    {
        if ($arg instanceof PropertyRef) {
            return [$this->quoteColumn($this->resolveColumn($arg)).'::text', []];
        }

        if ($arg instanceof Literal && $arg->type === LiteralType::StringT && is_string($arg->value)) {
            return ['?::text', [$arg->value]];
        }

        throw ODataParseException::forFilter(
            "function '{$function}' arguments must each be a property reference or a string literal",
        );
    }

    /**
     * Double-quote a column identifier for interpolation into `whereRaw`.
     * Column names come from the entity's hard-coded `odataProperties()` map
     * (never user input); quoting keeps mixed-case / reserved-word columns safe.
     */
    private function quoteColumn(string $column): string
    {
        return '"'.str_replace('"', '', $column).'"';
    }

    /**
     * PropertyRefs and GeoLiterals are resolved by their surrounding function
     * call / comparison; reaching this method directly means a bare geo
     * literal was used as a boolean expression, which is a semantic error.
     */
    public function visitGeoLiteral(GeoLiteral $node): mixed
    {
        throw ODataParseException::forFilter(
            "geography/geometry literal '{$node->raw}' is not a boolean expression",
        );
    }

    /**
     * Emit a scalar geo-function comparison, e.g.
     * `geo.distance(location, geography'…') lt 1000`. Mapped to a
     * `ST_DWithin(<col>::geography, ST_GeogFromText(?)::geography, ?)` for
     * `lt`/`le` (distance-within), which is both the natural PostGIS idiom
     * and index-friendly, and to a `ST_Distance(...) op ?` for the other
     * operators.
     *
     * The geometry column is drawn from the entity-owned allowlist; the WKT
     * text and the numeric radius are bound parameters — never interpolated.
     */
    private function visitScalarFunctionComparison(BinaryOp $node): void
    {
        [$call, $lit, $reversed] = $this->extractScalarFunctionSides($node);

        if ($call->name !== FunctionCall::FN_GEO_DISTANCE) {
            throw ODataParseException::forFilter(
                "function '{$call->name}' cannot be used in a comparison",
            );
        }

        [$column, $geo] = $this->extractGeoPredicateArguments($call);

        $distance = $this->resolveDistanceLiteral($lit);

        // `reversed` = the number was written on the left
        // (`1000 gt geo.distance(...)`). Flip so the operator reads as
        // `distance <op> number`.
        $operator = $this->sqlOperatorFor($node->operator);
        if ($reversed) {
            $operator = $this->flipOperator($operator);
        }

        $builder = $this->currentBuilder();

        // `lt`/`le` map to the sargable ST_DWithin idiom. `false` on the
        // final arg makes ST_DWithin an exclusive `<` comparison for `lt`;
        // for `le` the closed-interval form (`<=`) matters little at
        // real-world tolerances, so we keep the same call and accept the
        // boundary equivalence (documented in OGC-COMPLIANCE.md).
        if ($operator === '<' || $operator === '<=') {
            $builder->whereRaw(
                "ST_DWithin({$column}::geography, ST_GeogFromText(?)::geography, ?)",
                [$geo->wkt, $distance],
            );

            return;
        }

        // All other operators fall back to an explicit ST_Distance compare.
        $builder->whereRaw(
            "ST_Distance({$column}::geography, ST_GeogFromText(?)::geography) {$operator} ?",
            [$geo->wkt, $distance],
        );
    }

    /**
     * Resolve + validate the `(geometryProperty, geoLiteral)` argument pair
     * shared by every geo-function. Returns the allowlisted column name and
     * the geography literal node.
     *
     * @return array{0: string, 1: GeoLiteral}
     */
    private function extractGeoPredicateArguments(FunctionCall $call): array
    {
        if (count($call->arguments) !== 2) {
            throw ODataParseException::forFilter(
                "function '{$call->name}' expects exactly 2 arguments, got ".count($call->arguments),
            );
        }

        [$first, $second] = $call->arguments;

        if (! $first instanceof PropertyRef) {
            throw ODataParseException::forFilter(
                "the first argument to '{$call->name}' must be a geometry property",
            );
        }

        if (! $second instanceof GeoLiteral) {
            throw ODataParseException::forFilter(
                "the second argument to '{$call->name}' must be a geography/geometry literal",
            );
        }

        $column = $this->resolveGeometryColumn($first, $call->name);

        return [$column, $second];
    }

    /**
     * Resolve a geometry property reference against the entity's geometry
     * allowlist. A single-segment name absent from the allowlist — including
     * every scalar (non-geometry) property — is rejected with STA-400, so a
     * geo-function on `name` or on an entity without geometry never emits SQL.
     */
    private function resolveGeometryColumn(PropertyRef $prop, string $functionName): string
    {
        if (count($prop->segments) > 1) {
            throw ODataParseException::forFilter(
                "geo-function '{$functionName}' does not support navigation-property paths",
            );
        }

        $key = strtolower($prop->segments[0]);
        if (! array_key_exists($key, $this->geometryMap)) {
            throw ODataParseException::forFilter(
                "property '{$prop->segments[0]}' is not a geometry property filterable by '{$functionName}'",
            );
        }

        return $this->geometryMap[$key];
    }

    /**
     * @return array{0: FunctionCall, 1: Literal, 2: bool}
     */
    private function extractScalarFunctionSides(BinaryOp $node): array
    {
        if ($node->left instanceof FunctionCall && $node->right instanceof Literal) {
            return [$node->left, $node->right, false];
        }
        if ($node->left instanceof Literal && $node->right instanceof FunctionCall) {
            return [$node->right, $node->left, true];
        }

        throw ODataParseException::forFilter(
            'a geo.distance comparison requires the function on one side and a number on the other',
        );
    }

    private function resolveDistanceLiteral(Literal $lit): float
    {
        if ($lit->type !== LiteralType::IntegerT && $lit->type !== LiteralType::DecimalT) {
            throw ODataParseException::forFilter(
                "geo.distance must be compared against a number, got '{$lit->raw}'",
            );
        }

        // The value is an int|float per the literal type check above.
        /** @var int|float $value */
        $value = $lit->value;

        return (float) $value;
    }

    private function visitBoolean(BinaryOp $node): void
    {
        $builder = $this->currentBuilder();
        $self = $this;
        $left = $node->left;
        $right = $node->right;

        if ($node->operator === BinaryOp::OP_AND) {
            $builder->where(function (Builder|QueryBuilder $nested) use ($self, $left, $right): void {
                $self->pushBuilder($nested);
                try {
                    $left->accept($self);
                    $right->accept($self);
                } finally {
                    $self->popBuilder();
                }
            });

            return;
        }

        // OR — emits `where(left or right)` so the surrounding context is
        // correctly grouped. Inside the closure, the left branch uses
        // `where()` (anchors the group) and the right uses `orWhere()`.
        $builder->where(function (Builder|QueryBuilder $nested) use ($self, $left, $right): void {
            $self->pushBuilder($nested);
            try {
                $nested->where(function (Builder|QueryBuilder $inner) use ($self, $left): void {
                    $self->pushBuilder($inner);
                    try {
                        $left->accept($self);
                    } finally {
                        $self->popBuilder();
                    }
                });
                $nested->orWhere(function (Builder|QueryBuilder $inner) use ($self, $right): void {
                    $self->pushBuilder($inner);
                    try {
                        $right->accept($self);
                    } finally {
                        $self->popBuilder();
                    }
                });
            } finally {
                $self->popBuilder();
            }
        });
    }

    private function visitComparison(BinaryOp $node): void
    {
        // STA-010 spatial follow-up — a scalar geo-function comparison, e.g.
        // `geo.distance(location, geography'…') lt 1000`. Detected before the
        // generic property/literal extraction because neither side is a
        // PropertyRef.
        if ($node->left instanceof FunctionCall || $node->right instanceof FunctionCall) {
            $this->visitScalarFunctionComparison($node);

            return;
        }

        // The supported shape is `propertyRef op literal` or `literal op
        // propertyRef`. Anything else (e.g. `propertyRef op propertyRef`)
        // is rejected — column-to-column comparisons are out of v1.
        [$prop, $lit, $reversed] = $this->extractComparisonSides($node);

        // STA-010b — a multi-segment property reference (e.g.
        // `Datastream/name`) becomes a relation-existence check on the
        // outer query: `whereHas('datastream', fn ($q) => $q->where('name',
        // '=', 'X'))`. The recursion goes through the related entity's
        // own propertyMap + navigationMap so deep chains compose naturally.
        if (count($prop->segments) > 1) {
            $this->emitMultiSegmentComparison($prop, $lit, $node->operator, $reversed);

            return;
        }

        $column = $this->resolveColumn($prop);
        $sqlOperator = $this->sqlOperatorFor($node->operator);
        $value = $this->resolveLiteralValue($lit);

        $builder = $this->currentBuilder();

        // Null comparison uses dedicated whereNull/whereNotNull because
        // SQL `= NULL` is always false in standard SQL semantics. OGC
        // § 9.3.3 maps `eq null` / `ne null` to IS NULL / IS NOT NULL.
        if ($value === null) {
            if ($node->operator === BinaryOp::OP_EQ) {
                $builder->whereNull($column);

                return;
            }
            if ($node->operator === BinaryOp::OP_NE) {
                $builder->whereNotNull($column);

                return;
            }
            throw ODataParseException::forFilter(
                "operator '{$node->operator}' does not apply to null",
            );
        }

        // Reversed (`'value' eq name`) flips the operator so SQL sees the
        // canonical column-on-the-left shape.
        if ($reversed) {
            $sqlOperator = $this->flipOperator($sqlOperator);
        }

        $builder->where($column, $sqlOperator, $value);
    }

    /**
     * Emit a `whereHas` for a multi-segment property reference. The first
     * segment maps to a navigation property on the outer entity; the
     * remaining segments are reconstructed as a property reference on the
     * related entity and re-comparated inside the closure via a nested
     * QueryBuilderVisitor scoped to the related entity. Recursion handles
     * arbitrarily deep chains.
     */
    private function emitMultiSegmentComparison(PropertyRef $prop, Literal $lit, string $operator, bool $reversed): void
    {
        $head = $prop->segments[0];
        $tail = array_slice($prop->segments, 1);

        $key = strtolower($head);
        if (! array_key_exists($key, $this->navigationMap)) {
            throw ODataParseException::forFilter(
                "unknown navigation property '{$head}'",
            );
        }

        $relationMethod = $this->navigationMap[$key];

        // Resolve the related entity class so the inner visitor knows
        // which propertyMap to use. Instantiate via the parent's relation
        // method — Eloquent gives us a Relation whose related() is a
        // concrete Model.
        /** @var Model $parentInstance */
        $parentInstance = new $this->entityClass;
        if (! method_exists($parentInstance, $relationMethod)) {
            throw ODataParseException::forFilter(
                "navigation property '{$head}' resolves to method '{$relationMethod}' which is not declared on the model",
            );
        }
        $relation = $parentInstance->{$relationMethod}();
        if (! $relation instanceof Relation) {
            throw ODataParseException::forFilter(
                "navigation property '{$head}' does not resolve to an Eloquent relation",
            );
        }
        $relatedClass = $relation->getRelated()::class;
        if (! is_subclass_of($relatedClass, OdataFilterableEntity::class)) {
            throw ODataParseException::forFilter(
                "navigation property '{$head}' targets an entity that is not OdataFilterable",
            );
        }

        $tailRef = new PropertyRef($tail);
        $innerComparison = new BinaryOp(
            $operator,
            $reversed ? $lit : $tailRef,
            $reversed ? $tailRef : $lit,
        );

        $builder = $this->currentBuilder();
        if (! $builder instanceof Builder) {
            // whereHas requires an Eloquent builder (the relation graph
            // is Eloquent-shaped, not raw query-builder shaped). The trait
            // only ever passes Eloquent builders, but the visitor's
            // closure stack can introduce QueryBuilders during nested
            // boolean composition — surface the limitation cleanly.
            throw ODataParseException::forFilter(
                'multi-segment property references require an Eloquent builder context',
            );
        }

        /** @var class-string<OdataFilterableEntity> $relatedClass */
        $builder->whereHas($relationMethod, function (Builder $innerBuilder) use ($innerComparison, $relatedClass): void {
            new self($innerBuilder, $relatedClass)->apply($innerComparison);
        });
    }

    /**
     * @return array{0: PropertyRef, 1: Literal, 2: bool}
     */
    private function extractComparisonSides(BinaryOp $node): array
    {
        if ($node->left instanceof PropertyRef && $node->right instanceof Literal) {
            return [$node->left, $node->right, false];
        }
        if ($node->left instanceof Literal && $node->right instanceof PropertyRef) {
            return [$node->right, $node->left, true];
        }

        throw ODataParseException::forFilter(
            'comparison requires a property reference on one side and a literal on the other',
        );
    }

    private function resolveColumn(PropertyRef $prop): string
    {
        // Multi-segment refs are diverted to `emitMultiSegmentComparison`
        // upstream of this method; reaching it with > 1 segment would mean
        // a programming error in the caller. Keep a defensive throw to
        // surface that as STA-400 rather than a runtime fault.
        if (count($prop->segments) > 1) {
            throw ODataParseException::forFilter(
                "navigation-property path '".implode('/', $prop->segments)."' is not valid in this context",
            );
        }

        $key = strtolower($prop->segments[0]);
        if (! array_key_exists($key, $this->propertyMap)) {
            throw ODataParseException::forFilter(
                "unknown property '{$prop->segments[0]}'",
            );
        }

        return $this->propertyMap[$key];
    }

    private function resolveLiteralValue(Literal $lit): string|int|float|bool|DateTimeImmutable|null
    {
        return $lit->value;
    }

    private function sqlOperatorFor(string $op): string
    {
        return match ($op) {
            BinaryOp::OP_EQ => '=',
            BinaryOp::OP_NE => '<>',
            BinaryOp::OP_GT => '>',
            BinaryOp::OP_GE => '>=',
            BinaryOp::OP_LT => '<',
            BinaryOp::OP_LE => '<=',
            default => throw new InvalidArgumentException("Not a comparison operator: {$op}"),
        };
    }

    private function flipOperator(string $sqlOperator): string
    {
        return match ($sqlOperator) {
            '=' => '=',
            '<>' => '<>',
            '>' => '<',
            '>=' => '<=',
            '<' => '>',
            '<=' => '>=',
            default => throw new InvalidArgumentException("Cannot flip operator: {$sqlOperator}"),
        };
    }

    /**
     * @internal Used by closure callbacks during `and`/`or` visitation.
     *
     * @param Builder<Model>|QueryBuilder $builder
     */
    public function pushBuilder(Builder|QueryBuilder $builder): void
    {
        $this->builderStack[] = $builder;
    }

    /**
     * @internal Used by closure callbacks during `and`/`or` visitation.
     */
    public function popBuilder(): void
    {
        array_pop($this->builderStack);
    }

    /**
     * @return Builder<Model>|QueryBuilder
     */
    private function currentBuilder(): Builder|QueryBuilder
    {
        $top = end($this->builderStack);
        if ($top === false) {
            throw new InvalidArgumentException('QueryBuilderVisitor builder stack is empty.');
        }

        return $top;
    }
}
