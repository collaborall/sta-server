<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\BinaryOp;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\ExpandItem;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\FunctionCall;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\GeoLiteral;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Literal;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\LiteralType;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Node;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\OrderByItem;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\OrderByList;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\PropertyRef;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\SelectList;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\UnaryOp;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Recursive-descent parser for the OData `$filter` subset documented in
 * ADR-0013. Consumes a token stream produced by {@see Lexer} and yields
 * an AST rooted in the abstract {@see Node} type.
 *
 * Grammar (in the same shape as ADR-0013):
 *
 * ```
 * expression  := orExpr
 * orExpr      := andExpr ('or' andExpr)*
 * andExpr     := notExpr ('and' notExpr)*
 * notExpr     := 'not' notExpr | primary
 * primary     := '(' expression ')' | comparison
 * comparison  := operand cmpOp operand
 * operand     := literal | propertyRef
 * ```
 *
 * Parentheses live at the `primary` level rather than inside `operand` so a
 * parenthesised boolean subexpression can compose with `and` / `or` /
 * `not` at the outer precedence levels (e.g. `(a eq 1) or (b eq 2)`,
 * `not (a eq 1)`). A bare property reference or literal is only a valid
 * comparison operand, never a standalone expression.
 *
 * Every malformed token sequence throws an {@see ODataParseException} with
 * `target: $filter` and the offending position propagated from the lexer.
 */
final class Parser
{
    /**
     * @var list<Token>
     */
    private array $tokens;

    private int $position = 0;

    /**
     * Default constructor drives the lexer for `$filter` — the top-level
     * parser entry point. Use the static factories `parseExpand`,
     * `parseSelect`, `parseOrderBy` to drive the lexer for the other three
     * options so lex errors carry the right OGC envelope `target`.
     */
    public function __construct(string $input, string $target = '$filter')
    {
        $this->tokens = new Lexer($input, $target)->tokenise();
    }

    /**
     * Static entry-point for `$expand`. Returns the parsed list of expand
     * items. Per OGC § 9.4.3 the value is a comma-separated list of
     * navigation paths, each optionally followed by a parenthesised group
     * of inner options.
     *
     * Errors carry `target: $expand` so the OGC envelope points clients at
     * the right query option.
     *
     * @return list<ExpandItem>
     */
    public static function parseExpand(string $input): array
    {
        $parser = new self($input, '$expand');

        $first = $parser->current();
        if ($first->type === TokenType::Eof) {
            throw ODataParseException::forExpand(
                'expression must not be empty',
                position: $first->position,
            );
        }

        $items = $parser->parseExpandList();

        $trailing = $parser->current();
        if ($trailing->type !== TokenType::Eof) {
            throw ODataParseException::forExpand(
                "unexpected token '{$trailing->lexeme}'",
                position: $trailing->position,
            );
        }

        return $items;
    }

    /**
     * Static entry-point for `$select` (OGC § 9.4.4). Returns the parsed
     * comma-separated list of OGC PascalCase property names. Nested paths
     * (`Datastream/name`) are rejected per RULES.md R5.4 — `$select`
     * projects on the current entity only.
     *
     * Errors carry `target: $select`.
     *
     * BNF (ADR-0013 Subsequent Revisions, STA-010c):
     *
     * ```
     * selectList := IDENT (',' IDENT)*
     * ```
     */
    public static function parseSelect(string $input): SelectList
    {
        $parser = new self($input, '$select');

        $first = $parser->current();
        if ($first->type === TokenType::Eof) {
            throw ODataParseException::forSelect(
                '$select must not be empty',
                position: $first->position,
            );
        }

        $properties = $parser->parseSelectItems();

        $trailing = $parser->current();
        if ($trailing->type !== TokenType::Eof) {
            throw ODataParseException::forSelect(
                "unexpected token '{$trailing->lexeme}'",
                position: $trailing->position,
            );
        }

        return new SelectList($properties);
    }

    /**
     * Static entry-point for `$orderby` (OGC § 9.4.5). Returns the parsed
     * comma-separated list of `<property> [asc|desc]` pairs in declaration
     * order. Nested paths are rejected per RULES.md R5.4 — `$orderby`
     * sorts on the current entity only.
     *
     * Errors carry `target: $orderby`.
     *
     * BNF (ADR-0013 Subsequent Revisions, STA-010c):
     *
     * ```
     * orderByList := orderByItem (',' orderByItem)*
     * orderByItem := IDENT ('asc' | 'desc')?
     * ```
     *
     * Direction defaults to `asc` when omitted. The direction tokens are
     * regular identifiers in the lexer — the parser disambiguates by lex
     * value, case-insensitively, immediately after the property identifier.
     */
    public static function parseOrderBy(string $input): OrderByList
    {
        $parser = new self($input, '$orderby');

        $first = $parser->current();
        if ($first->type === TokenType::Eof) {
            throw ODataParseException::forOrderBy(
                '$orderby must not be empty',
                position: $first->position,
            );
        }

        $items = $parser->parseOrderByItems();

        $trailing = $parser->current();
        if ($trailing->type !== TokenType::Eof) {
            throw ODataParseException::forOrderBy(
                "unexpected token '{$trailing->lexeme}'",
                position: $trailing->position,
            );
        }

        return new OrderByList($items);
    }

    public function parse(): Node
    {
        $first = $this->current();
        if ($first->type === TokenType::Eof) {
            throw ODataParseException::forFilter(
                'expression must not be empty',
                position: $first->position,
            );
        }

        $expr = $this->parseOr();

        $trailing = $this->current();
        if ($trailing->type !== TokenType::Eof) {
            throw ODataParseException::forFilter(
                "unexpected token '{$trailing->lexeme}'",
                position: $trailing->position,
            );
        }

        return $expr;
    }

    private function parseOr(): Node
    {
        $left = $this->parseAnd();
        while ($this->current()->type === TokenType::OrOp) {
            $this->advance();
            $right = $this->parseAnd();
            $left = new BinaryOp(BinaryOp::OP_OR, $left, $right);
        }

        return $left;
    }

    private function parseAnd(): Node
    {
        $left = $this->parseNot();
        while ($this->current()->type === TokenType::AndOp) {
            $this->advance();
            $right = $this->parseNot();
            $left = new BinaryOp(BinaryOp::OP_AND, $left, $right);
        }

        return $left;
    }

    private function parseNot(): Node
    {
        if ($this->current()->type === TokenType::NotOp) {
            $this->advance();

            return new UnaryOp(UnaryOp::OP_NOT, $this->parseNot());
        }

        return $this->parsePrimary();
    }

    private function parsePrimary(): Node
    {
        // A parenthesised group at the boolean level — composes with the
        // outer `and` / `or` / `not`. Distinct from a parenthesised
        // comparison operand (which the grammar deliberately disallows: a
        // bare property reference is only valid inside a comparison).
        if ($this->current()->type === TokenType::LParen) {
            $this->advance();
            $expr = $this->parseOr();
            $closing = $this->current();
            if ($closing->type !== TokenType::RParen) {
                throw ODataParseException::forFilter(
                    "expected ')', got '{$closing->lexeme}'",
                    position: $closing->position,
                );
            }
            $this->advance();

            return $expr;
        }

        // STA-010 spatial follow-up — a geo-function at the primary level.
        // Two valid shapes:
        //   - a boolean predicate standing alone: `geo.intersects(...)`;
        //   - a scalar function compared to a number:
        //     `geo.distance(...) lt 1000`.
        // We parse the call, then look at what follows. A comparison operator
        // means this is the left operand of a comparison (valid for scalar
        // functions); its absence means the call must be a boolean predicate,
        // otherwise it is a bare scalar and a client error surfaced as
        // STA-400.
        if ($this->current()->type === TokenType::FunctionName) {
            $call = $this->parseFunctionCall();

            if ($this->currentIsComparisonOperator()) {
                return $this->finishComparison($call);
            }

            if (! $call->isBoolean()) {
                throw ODataParseException::forFilter(
                    "function '{$call->name}' returns a value and must be compared (e.g. '{$call->name}(...) lt 1000')",
                    position: $this->current()->position,
                );
            }

            return $call;
        }

        return $this->parseComparison();
    }

    /**
     * Function-call production (STA-010 spatial follow-up).
     *
     * ```
     * functionCall := FUNCTION_NAME '(' argument (',' argument)* ')'
     * argument     := propertyRef | geoLiteral | literal
     * ```
     *
     * The lexer only emits a `FunctionName` token for the supported
     * geospatial names, and the {@see FunctionCall} constructor guards the
     * name against the same allowlist — so an unsupported function is
     * rejected as STA-400 before the visitor runs. Arity + argument-type
     * validation happens in the visitor (it owns the geometry-column
     * allowlist), keeping the parser purely syntactic.
     */
    private function parseFunctionCall(): FunctionCall
    {
        $nameToken = $this->current();
        $name = $nameToken->lexeme;
        $this->advance();

        $open = $this->current();
        if ($open->type !== TokenType::LParen) {
            throw ODataParseException::forFilter(
                "expected '(' after function '{$name}', got '{$open->lexeme}'",
                position: $open->position,
            );
        }
        $this->advance();

        $arguments = [$this->parseFunctionArgument()];
        while ($this->current()->type === TokenType::Comma) {
            $this->advance();
            $arguments[] = $this->parseFunctionArgument();
        }

        $close = $this->current();
        if ($close->type !== TokenType::RParen) {
            throw ODataParseException::forFilter(
                "expected ')' to close function '{$name}', got '{$close->lexeme}'",
                position: $close->position,
            );
        }
        $this->advance();

        try {
            return new FunctionCall($name, $arguments);
        } catch (InvalidArgumentException $e) {
            // The lexer already gates the name, so this is defence-in-depth;
            // surface it as STA-400 rather than a 500 if the two sets ever
            // drift apart.
            throw ODataParseException::forFilter(
                "unknown filter function '{$name}'",
                position: $nameToken->position,
                previous: $e,
            );
        }
    }

    /**
     * A single function argument: a property reference, a geography/geometry
     * literal, or a scalar literal. The visitor enforces which argument
     * shapes each function accepts.
     */
    private function parseFunctionArgument(): Node
    {
        $token = $this->current();

        if ($token->type === TokenType::Identifier) {
            return $this->parsePropertyRef();
        }

        if ($token->type === TokenType::GeoLiteral) {
            return $this->parseGeoLiteral();
        }

        return $this->parseLiteral();
    }

    private function parseComparison(): BinaryOp
    {
        $left = $this->parseOperand();

        return $this->finishComparison($left);
    }

    /**
     * Finish a comparison given an already-parsed left operand. Split out so
     * a geo-function primary (`geo.distance(...)`) can compose as the left
     * side of a comparison without being re-parsed.
     */
    private function finishComparison(Node $left): BinaryOp
    {
        $token = $this->current();
        $op = match ($token->type) {
            TokenType::Eq => BinaryOp::OP_EQ,
            TokenType::Ne => BinaryOp::OP_NE,
            TokenType::Gt => BinaryOp::OP_GT,
            TokenType::Ge => BinaryOp::OP_GE,
            TokenType::Lt => BinaryOp::OP_LT,
            TokenType::Le => BinaryOp::OP_LE,
            default => throw ODataParseException::forFilter(
                "expected comparison operator, got '{$token->lexeme}'",
                position: $token->position,
            ),
        };

        $this->advance();
        $right = $this->parseOperand();

        return new BinaryOp($op, $left, $right);
    }

    private function currentIsComparisonOperator(): bool
    {
        return match ($this->current()->type) {
            TokenType::Eq, TokenType::Ne, TokenType::Gt,
            TokenType::Ge, TokenType::Lt, TokenType::Le => true,
            default => false,
        };
    }

    private function parseOperand(): Node
    {
        $token = $this->current();

        if ($token->type === TokenType::Identifier) {
            return $this->parsePropertyRef();
        }

        // STA-010 spatial follow-up — a scalar geo-function operand, e.g. the
        // left side of `geo.distance(location, geography'…') lt 1000`. A
        // boolean function on an operand side (`geo.intersects(...) eq true`)
        // is not part of the supported surface; the visitor rejects the
        // resulting comparison shape with STA-400.
        if ($token->type === TokenType::FunctionName) {
            return $this->parseFunctionCall();
        }

        // A geography/geometry literal can appear as a comparison operand too
        // (defence-in-depth — the meaningful use is as a function argument).
        if ($token->type === TokenType::GeoLiteral) {
            return $this->parseGeoLiteral();
        }

        return $this->parseLiteral();
    }

    /**
     * Parse a geography/geometry literal token into a {@see GeoLiteral} node.
     * The lexer has already stripped the type prefix and quotes, so the
     * lexeme is the inner body — either a bare WKT string or the extended
     * `SRID=<n>;WKT` form. We split off an optional `SRID=` prefix and default
     * the SRID to 4326 (the only SRID the geometry columns store).
     */
    private function parseGeoLiteral(): GeoLiteral
    {
        $token = $this->current();
        $this->advance();

        $body = trim($token->lexeme);
        $srid = GeoLiteral::DEFAULT_SRID;
        $wkt = $body;

        if (preg_match('/^SRID\s*=\s*(\d+)\s*;\s*(.+)$/is', $body, $matches) === 1) {
            $srid = (int) $matches[1];
            $wkt = trim($matches[2]);
        }

        if ($wkt === '') {
            throw ODataParseException::forFilter(
                'empty geography/geometry literal',
                position: $token->position,
            );
        }

        $this->assertWellFormedWkt($wkt, $token->position);

        return new GeoLiteral($token->lexeme, $wkt, $srid);
    }

    /**
     * Syntactically validate a WKT body BEFORE it reaches PostGIS so a
     * malformed literal is a clean STA-400 rather than a query-time 500. This
     * is intentionally strict: the body must be one of the OGC simple-feature
     * geometry types followed by a balanced, comma/number/whitespace-only
     * coordinate group. That character allowlist also removes any avenue for
     * SQL injection through the literal (no quotes, semicolons, or comment
     * markers can survive it) — belt-and-braces alongside the parameter
     * binding the visitor already uses.
     */
    private function assertWellFormedWkt(string $wkt, int $position): void
    {
        // Recognised OGC/ISO simple-feature geometry keywords. `EMPTY` is
        // allowed as the geometry body (e.g. `POINT EMPTY`).
        $type = '(?:POINT|LINESTRING|POLYGON|MULTIPOINT|MULTILINESTRING|MULTIPOLYGON|GEOMETRYCOLLECTION)';
        // Coordinate body: digits, signs, decimal points, exponent markers,
        // whitespace, commas and nested parentheses only. No quotes, no `;`.
        $coordinates = '(?:\(\s*[-+0-9.eE,\s()]*\)|EMPTY)';

        if (preg_match('/^\s*'.$type.'\s*(?:Z|M|ZM)?\s*'.$coordinates.'\s*$/i', $wkt) !== 1) {
            throw ODataParseException::forFilter(
                'malformed WKT in geography/geometry literal',
                position: $position,
            );
        }

        // Balanced parentheses — the character class above cannot enforce
        // nesting depth, so a stray `(`/`)` count mismatch is caught here.
        if (substr_count($wkt, '(') !== substr_count($wkt, ')')) {
            throw ODataParseException::forFilter(
                'unbalanced parentheses in geography/geometry literal',
                position: $position,
            );
        }
    }

    private function parsePropertyRef(): PropertyRef
    {
        $segments = [$this->current()->lexeme];
        $this->advance();

        while ($this->current()->type === TokenType::Slash) {
            $this->advance();
            $next = $this->current();
            if ($next->type !== TokenType::Identifier) {
                throw ODataParseException::forFilter(
                    "expected property segment after '/', got '{$next->lexeme}'",
                    position: $next->position,
                );
            }
            $segments[] = $next->lexeme;
            $this->advance();
        }

        return new PropertyRef($segments);
    }

    private function parseLiteral(): Literal
    {
        $token = $this->current();

        switch ($token->type) {
            case TokenType::String:
                $this->advance();

                return new Literal(LiteralType::StringT, $token->lexeme, "'".$token->lexeme."'");

            case TokenType::Number:
                $this->advance();

                return $this->buildNumericLiteral($token);

            case TokenType::DateTime:
                $this->advance();

                return $this->buildDateTimeLiteral($token);

            case TokenType::BoolTrue:
                $this->advance();

                return new Literal(LiteralType::BoolT, true, 'true');

            case TokenType::BoolFalse:
                $this->advance();

                return new Literal(LiteralType::BoolT, false, 'false');

            case TokenType::NullLit:
                $this->advance();

                return new Literal(LiteralType::NullT, null, 'null');

            default:
                throw ODataParseException::forFilter(
                    "expected literal or property reference, got '{$token->lexeme}'",
                    position: $token->position,
                );
        }
    }

    private function buildNumericLiteral(Token $token): Literal
    {
        $raw = $token->lexeme;
        // Decimal if any of '.', 'e', 'E' is present in the lexeme.
        $isDecimal = str_contains($raw, '.') || str_contains($raw, 'e') || str_contains($raw, 'E');

        if ($isDecimal) {
            return new Literal(LiteralType::DecimalT, (float) $raw, $raw);
        }

        return new Literal(LiteralType::IntegerT, (int) $raw, $raw);
    }

    private function buildDateTimeLiteral(Token $token): Literal
    {
        try {
            $dt = new DateTimeImmutable($token->lexeme);
        } catch (Throwable $e) {
            throw ODataParseException::forFilter(
                "could not parse datetime literal '{$token->lexeme}'",
                position: $token->position,
                previous: $e,
            );
        }

        return new Literal(LiteralType::DateTimeT, $dt, $token->lexeme);
    }

    /**
     * `$expand` grammar (ADR-0013 Subsequent Revisions):
     *
     * ```
     * expandList   := expandItem (',' expandItem)*
     * expandItem   := propertyPath ( '(' expandOptions ')' )?
     * propertyPath := IDENT ('/' IDENT)*
     * ```
     *
     * @return list<ExpandItem>
     */
    private function parseExpandList(): array
    {
        $items = [$this->parseExpandItem()];

        while ($this->current()->type === TokenType::Comma) {
            $this->advance();
            $items[] = $this->parseExpandItem();
        }

        return $items;
    }

    private function parseExpandItem(): ExpandItem
    {
        $first = $this->current();
        if ($first->type !== TokenType::Identifier) {
            throw ODataParseException::forExpand(
                "expected navigation property name, got '{$first->lexeme}'",
                position: $first->position,
            );
        }

        $segments = [$first->lexeme];
        $this->advance();

        while ($this->current()->type === TokenType::Slash) {
            $this->advance();
            $next = $this->current();
            if ($next->type !== TokenType::Identifier) {
                throw ODataParseException::forExpand(
                    "expected property segment after '/', got '{$next->lexeme}'",
                    position: $next->position,
                );
            }
            $segments[] = $next->lexeme;
            $this->advance();
        }

        $options = [];
        if ($this->current()->type === TokenType::LParen) {
            $this->advance();
            $options = $this->parseExpandOptions();
            $closing = $this->current();
            if ($closing->type !== TokenType::RParen) {
                throw ODataParseException::forExpand(
                    "expected ')' after expand options, got '{$closing->lexeme}'",
                    position: $closing->position,
                );
            }
            $this->advance();
        }

        return new ExpandItem($segments, $options);
    }

    /**
     * Parse the semicolon-separated inner option list of an expand item.
     *
     * ```
     * expandOptions := expandOption (';' expandOption)*
     * expandOption  := '$filter=' filterExpr
     *                | '$top='    INTEGER
     *                | '$skip='   INTEGER
     *                | '$count='  BOOLEAN
     *                | '$expand=' expandList
     *                | '$select=' selectList     // applied by the planner (STA-010c)
     *                | '$orderby=' orderByList   // applied by the planner (STA-010c)
     * ```
     *
     * @return array{filter?: Node, top?: int, skip?: int, count?: bool, expand?: list<ExpandItem>, select?: list<string>, orderby?: list<array{property: string, direction: string}>}
     */
    private function parseExpandOptions(): array
    {
        /**
         * @var array{filter?: Node, top?: int, skip?: int, count?: bool, expand?: list<ExpandItem>, select?: list<string>, orderby?: list<array{property: string, direction: string}>} $options
         */
        $options = [];

        while (true) {
            $head = $this->current();
            if ($head->type !== TokenType::DollarIdentifier) {
                throw ODataParseException::forExpand(
                    "expected inner option (e.g. \$filter, \$top), got '{$head->lexeme}'",
                    position: $head->position,
                );
            }

            $name = $head->lexeme;
            $this->advance();

            $eq = $this->current();
            if ($eq->type !== TokenType::Equals) {
                throw ODataParseException::forExpand(
                    "expected '=' after '{$name}', got '{$eq->lexeme}'",
                    position: $eq->position,
                );
            }
            $this->advance();

            $options = $this->applyExpandOption($name, $head->position, $options);

            if ($this->current()->type !== TokenType::Semicolon) {
                break;
            }
            $this->advance(); // consume ';'
        }

        return $options;
    }

    /**
     * Parse the value of a single expand inner option and merge it into the
     * accumulator. Duplicate keys are rejected — repeating `$top` in one
     * expand item is meaningless and most likely a client bug.
     *
     * @param array{filter?: Node, top?: int, skip?: int, count?: bool, expand?: list<ExpandItem>, select?: list<string>, orderby?: list<array{property: string, direction: string}>} $accumulator
     * @return array{filter?: Node, top?: int, skip?: int, count?: bool, expand?: list<ExpandItem>, select?: list<string>, orderby?: list<array{property: string, direction: string}>}
     */
    private function applyExpandOption(string $name, int $namePosition, array $accumulator): array
    {
        $key = match ($name) {
            '$filter' => 'filter',
            '$top' => 'top',
            '$skip' => 'skip',
            '$count' => 'count',
            '$expand' => 'expand',
            '$select' => 'select',
            '$orderby' => 'orderby',
            default => throw ODataParseException::forExpand(
                "unknown inner option '{$name}'",
                position: $namePosition,
            ),
        };

        if (array_key_exists($key, $accumulator)) {
            throw ODataParseException::forExpand(
                "inner option '{$name}' supplied more than once in the same \$expand item",
                position: $namePosition,
            );
        }

        // reason: the previous `match($name)` in this method's caller
        // throws on any unknown inner-option name before we reach here, so
        // PHPStan correctly proves this match is exhaustive over the seven
        // supported keys. No default branch — adding one would be dead code.
        return match ($name) {
            '$filter' => array_merge($accumulator, ['filter' => $this->parseInnerFilter()]),
            '$top' => array_merge($accumulator, ['top' => $this->parseInnerNonNegativeInteger($name)]),
            '$skip' => array_merge($accumulator, ['skip' => $this->parseInnerNonNegativeInteger($name)]),
            '$count' => array_merge($accumulator, ['count' => $this->parseInnerBoolean($name)]),
            '$expand' => array_merge($accumulator, ['expand' => $this->parseExpandList()]),
            '$select' => array_merge($accumulator, ['select' => $this->parseInnerIdentList($name)]),
            '$orderby' => array_merge($accumulator, ['orderby' => $this->parseInnerOrderByList()]),
        };
    }

    /**
     * Parse an inner `$filter=<expr>` value. Reuses the same boolean
     * expression grammar `$filter` uses at the top level. The expression
     * runs until the inner-option terminator (`;` or `)`); a nested `(`
     * inside the expression is balanced by `parseOr → parsePrimary`.
     */
    private function parseInnerFilter(): Node
    {
        $first = $this->current();
        if ($first->type === TokenType::Semicolon || $first->type === TokenType::RParen) {
            throw ODataParseException::forExpand(
                'empty $filter inside $expand options',
                position: $first->position,
            );
        }

        return $this->parseOr();
    }

    private function parseInnerNonNegativeInteger(string $optionName): int
    {
        $token = $this->current();
        if ($token->type !== TokenType::Number) {
            throw ODataParseException::forExpand(
                "expected non-negative integer after '{$optionName}=', got '{$token->lexeme}'",
                position: $token->position,
            );
        }

        $lexeme = $token->lexeme;
        if (str_contains($lexeme, '.') || str_contains($lexeme, 'e') || str_contains($lexeme, 'E') || str_starts_with($lexeme, '-')) {
            throw ODataParseException::forExpand(
                "'{$optionName}' must be a non-negative integer, got '{$lexeme}'",
                position: $token->position,
            );
        }

        $this->advance();

        return (int) $lexeme;
    }

    private function parseInnerBoolean(string $optionName): bool
    {
        $token = $this->current();
        if ($token->type === TokenType::BoolTrue) {
            $this->advance();

            return true;
        }
        if ($token->type === TokenType::BoolFalse) {
            $this->advance();

            return false;
        }

        throw ODataParseException::forExpand(
            "'{$optionName}' must be 'true' or 'false', got '{$token->lexeme}'",
            position: $token->position,
        );
    }

    /**
     * Comma-separated identifier / annotation list — used for `$select`
     * inside an expand item. The {@see ExpandPlanner} validates and applies
     * these against the expanded entity so the child payload is projected
     * (STA-010c nested-select).
     *
     * @return list<string>
     */
    private function parseInnerIdentList(string $optionName): array
    {
        $items = [];
        $first = $this->current();
        if (! $this->isSelectItemToken($first)) {
            throw ODataParseException::forExpand(
                "expected property name after '{$optionName}=', got '{$first->lexeme}'",
                position: $first->position,
            );
        }
        $items[] = $first->lexeme;
        $this->advance();

        while ($this->current()->type === TokenType::Comma) {
            $this->advance();
            $next = $this->current();
            if (! $this->isSelectItemToken($next)) {
                throw ODataParseException::forExpand(
                    "expected property name after ',', got '{$next->lexeme}'",
                    position: $next->position,
                );
            }
            $items[] = $next->lexeme;
            $this->advance();
        }

        return $items;
    }

    /**
     * A `$select` item is either a plain property identifier or an OGC
     * control-information annotation (`@iot.id`, `@iot.selfLink`). Shared by
     * the top-level and inner (`$expand(...)`) select parsers so both accept
     * the same surface; the {@see SelectProjector} does the semantic
     * validation of which names the target entity actually exposes.
     */
    private function isSelectItemToken(Token $token): bool
    {
        return $token->type === TokenType::Identifier || $token->type === TokenType::Annotation;
    }

    /**
     * Top-level `$select` items — comma-separated identifiers, no nested
     * paths. The slash-rejection happens here (rather than in the lexer)
     * so the error position lines up with the offending slash token's
     * 1-based column.
     *
     * @return list<string>
     */
    private function parseSelectItems(): array
    {
        $items = [$this->parseSelectIdentifier()];

        while ($this->current()->type === TokenType::Comma) {
            $this->advance();
            $items[] = $this->parseSelectIdentifier();
        }

        return $items;
    }

    private function parseSelectIdentifier(): string
    {
        $token = $this->current();
        // STA-010c — `$select` items are either a property identifier or one
        // of the OGC control-information annotations (`@iot.id`,
        // `@iot.selfLink`); the projector decides which annotations are
        // valid for the target entity.
        if ($token->type !== TokenType::Identifier && $token->type !== TokenType::Annotation) {
            throw ODataParseException::forSelect(
                "expected property name, got '{$token->lexeme}'",
                position: $token->position,
            );
        }

        $name = $token->lexeme;
        $this->advance();

        // RULES.md R5.4 — `$select` is current-entity-only. A slash here
        // means the client tried `Datastream/name`-style nesting which we
        // explicitly do not support in v1.
        if ($this->current()->type === TokenType::Slash) {
            $slash = $this->current();
            throw ODataParseException::forSelect(
                "nested \$select paths are not supported (offending '/' after '{$name}')",
                position: $slash->position,
            );
        }

        return $name;
    }

    /**
     * Top-level `$orderby` items — comma-separated `<property> [asc|desc]`
     * pairs in declaration order. Direction defaults to `asc` when the
     * second token is not the case-insensitive keyword `asc`/`desc`.
     *
     * @return list<OrderByItem>
     */
    private function parseOrderByItems(): array
    {
        $items = [$this->parseOrderByItem()];

        while ($this->current()->type === TokenType::Comma) {
            $this->advance();
            $items[] = $this->parseOrderByItem();
        }

        return $items;
    }

    private function parseOrderByItem(): OrderByItem
    {
        $prop = $this->current();
        if ($prop->type !== TokenType::Identifier) {
            throw ODataParseException::forOrderBy(
                "expected property name, got '{$prop->lexeme}'",
                position: $prop->position,
            );
        }
        $this->advance();

        // Nested paths rejected at parse time (R5.4) — `$orderby` sorts on
        // the current entity only.
        if ($this->current()->type === TokenType::Slash) {
            $slash = $this->current();
            throw ODataParseException::forOrderBy(
                "nested \$orderby paths are not supported (offending '/' after '{$prop->lexeme}')",
                position: $slash->position,
            );
        }

        $direction = OrderByItem::ASC;
        $next = $this->current();
        if ($next->type === TokenType::Identifier) {
            $lowered = strtolower($next->lexeme);
            if ($lowered === OrderByItem::ASC || $lowered === OrderByItem::DESC) {
                $direction = $lowered;
                $this->advance();
            } else {
                // A bare trailing identifier that is neither `asc` nor `desc`
                // is a client mistake (`name xyz`) — reject explicitly.
                throw ODataParseException::forOrderBy(
                    "expected 'asc' or 'desc' after '{$prop->lexeme}', got '{$next->lexeme}'",
                    position: $next->position,
                );
            }
        }

        return new OrderByItem($prop->lexeme, $direction);
    }

    /**
     * Comma-separated `<property> [asc|desc]` pairs — used for `$orderby`
     * inside an expand item. Syntax accepted; planner defers to STA-010c.
     *
     * @return list<array{property: string, direction: string}>
     */
    private function parseInnerOrderByList(): array
    {
        $items = [$this->parseInnerOrderByItem()];

        while ($this->current()->type === TokenType::Comma) {
            $this->advance();
            $items[] = $this->parseInnerOrderByItem();
        }

        return $items;
    }

    /**
     * @return array{property: string, direction: string}
     */
    private function parseInnerOrderByItem(): array
    {
        $prop = $this->current();
        if ($prop->type !== TokenType::Identifier) {
            throw ODataParseException::forExpand(
                "expected property name in \$orderby, got '{$prop->lexeme}'",
                position: $prop->position,
            );
        }
        $this->advance();

        $direction = 'asc';
        $next = $this->current();
        if ($next->type === TokenType::Identifier) {
            $lowered = strtolower($next->lexeme);
            if ($lowered === 'asc' || $lowered === 'desc') {
                $direction = $lowered;
                $this->advance();
            }
        }

        return ['property' => $prop->lexeme, 'direction' => $direction];
    }

    private function current(): Token
    {
        return $this->tokens[$this->position];
    }

    private function advance(): Token
    {
        $token = $this->tokens[$this->position];
        if ($token->type !== TokenType::Eof) {
            $this->position++;
        }

        return $token;
    }
}
