<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\BinaryOp;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\ExpandItem;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\FunctionCall;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\GeoLiteral;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Literal;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\LiteralType;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Node;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\PropertyRef;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\UnaryOp;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Parser;

/**
 * Parser coverage — grammar verification for the v1 `$filter` AST.
 *
 * Locks operator precedence (or < and < not < comparison), associativity
 * (left for and/or), parenthesised grouping, and the malformed-input
 * rejection paths required by RULES.md R5.3.
 */
it('parses a simple equality', function (): void {
    $ast = new Parser("name eq 'Pump 1'")->parse();

    expect($ast)->toBeInstanceOf(BinaryOp::class);
    /** @var BinaryOp $ast */
    expect($ast->operator)->toBe('eq');
    expect($ast->left)->toBeInstanceOf(PropertyRef::class);
    expect($ast->right)->toBeInstanceOf(Literal::class);
});

it('parses each comparison operator', function (string $op): void {
    $ast = new Parser("a {$op} 1")->parse();

    expect($ast)->toBeInstanceOf(BinaryOp::class);
    /** @var BinaryOp $ast */
    expect($ast->operator)->toBe($op);
})->with(['eq', 'ne', 'gt', 'ge', 'lt', 'le']);

it('parses each literal type', function (): void {
    /** @var BinaryOp $intAst */
    $intAst = new Parser('id eq 5')->parse();
    /** @var Literal $intLit */
    $intLit = $intAst->right;
    expect($intLit->type)->toBe(LiteralType::IntegerT);
    expect($intLit->value)->toBe(5);

    /** @var BinaryOp $decAst */
    $decAst = new Parser('id eq 1.5')->parse();
    /** @var Literal $decLit */
    $decLit = $decAst->right;
    expect($decLit->type)->toBe(LiteralType::DecimalT);
    expect($decLit->value)->toBe(1.5);

    /** @var BinaryOp $boolAst */
    $boolAst = new Parser('id eq true')->parse();
    /** @var Literal $boolLit */
    $boolLit = $boolAst->right;
    expect($boolLit->type)->toBe(LiteralType::BoolT);
    expect($boolLit->value)->toBeTrue();

    /** @var BinaryOp $nullAst */
    $nullAst = new Parser('id eq null')->parse();
    /** @var Literal $nullLit */
    $nullLit = $nullAst->right;
    expect($nullLit->type)->toBe(LiteralType::NullT);

    /** @var BinaryOp $dtAst */
    $dtAst = new Parser('phenomenonTime gt 2026-01-15T00:00:00Z')->parse();
    /** @var Literal $dtLit */
    $dtLit = $dtAst->right;
    expect($dtLit->type)->toBe(LiteralType::DateTimeT);
});

it('accepts an ISO 8601 interval literal and keeps its start instant', function (): void {
    // OGC § 8.2.7 TimeInterval literal `<start>/<end>`; we persist the start
    // (ADR-0011), so the parsed literal is the start and the `/<end>` is
    // consumed and discarded. Previously this raised STA-400 on the '/'.
    $ast = new Parser('phenomenonTime eq 2026-07-15T07:44:16+00:00/2026-07-15T07:49:16.005000+00:00')->parse();

    expect($ast)->toBeInstanceOf(BinaryOp::class);
    /** @var BinaryOp $ast */
    expect($ast->operator)->toBe('eq');
    /** @var Literal $lit */
    $lit = $ast->right;
    expect($lit->type)->toBe(LiteralType::DateTimeT);
    expect($lit->raw)->toBe('2026-07-15T07:44:16+00:00');
});

it('respects and-over-or precedence', function (): void {
    $ast = new Parser('a eq 1 or b eq 2 and c eq 3')->parse();

    /** @var BinaryOp $ast */
    expect($ast->operator)->toBe('or');
    expect($ast->left)->toBeInstanceOf(BinaryOp::class);
    expect($ast->right)->toBeInstanceOf(BinaryOp::class);
    /** @var BinaryOp $rhs */
    $rhs = $ast->right;
    expect($rhs->operator)->toBe('and');
});

it('respects not-over-and precedence', function (): void {
    $ast = new Parser('not a eq 1 and b eq 2')->parse();

    /** @var BinaryOp $ast */
    expect($ast->operator)->toBe('and');
    expect($ast->left)->toBeInstanceOf(UnaryOp::class);
});

it('uses parentheses to override precedence', function (): void {
    $ast = new Parser('(a eq 1 or b eq 2) and c eq 3')->parse();

    /** @var BinaryOp $ast */
    expect($ast->operator)->toBe('and');
    expect($ast->left)->toBeInstanceOf(BinaryOp::class);
    /** @var BinaryOp $lhs */
    $lhs = $ast->left;
    expect($lhs->operator)->toBe('or');
});

it('parses property paths with multiple segments', function (): void {
    /** @var BinaryOp $ast */
    $ast = new Parser('Datastream/name eq 1')->parse();
    /** @var PropertyRef $ref */
    $ref = $ast->left;
    expect($ref->segments)->toBe(['Datastream', 'name']);
});

it('parses literal on the left side', function (): void {
    /** @var BinaryOp $ast */
    $ast = new Parser("'Pump 1' eq name")->parse();
    expect($ast->left)->toBeInstanceOf(Literal::class);
    expect($ast->right)->toBeInstanceOf(PropertyRef::class);
});

it('parses double negation', function (): void {
    /** @var UnaryOp $ast */
    $ast = new Parser('not not a eq 1')->parse();

    expect($ast)->toBeInstanceOf(UnaryOp::class);
    expect($ast->operator)->toBe('not');
    expect($ast->operand)->toBeInstanceOf(UnaryOp::class);
});

it('left-associates and chains', function (): void {
    /** @var BinaryOp $ast */
    $ast = new Parser('a eq 1 and b eq 2 and c eq 3')->parse();

    expect($ast->operator)->toBe('and');
    // Left-associative: ((a and b) and c)
    expect($ast->left)->toBeInstanceOf(BinaryOp::class);
});

it('rejects an empty filter', function (): void {
    expect(fn (): Node => new Parser('')->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects a missing right operand', function (): void {
    expect(fn (): Node => new Parser('name eq')->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects an unclosed parenthesis', function (): void {
    expect(fn (): Node => new Parser('(name eq 1')->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects trailing tokens', function (): void {
    expect(fn (): Node => new Parser('name eq 1 garbage')->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects a missing comparison operator', function (): void {
    expect(fn (): Node => new Parser("name 'foo'")->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects a property path ending in a slash', function (): void {
    expect(fn (): Node => new Parser('Datastream/ eq 1')->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects a leading and', function (): void {
    expect(fn (): Node => new Parser('and a eq 1')->parse())
        ->toThrow(ODataParseException::class);
});

it('preserves position info in errors', function (): void {
    // `name eq` is genuinely malformed at parse-time (missing right operand),
    // so the parser reports the offending position. `name eq garbage` would
    // not error here because `garbage` is a syntactically valid property
    // reference — semantic validation against the entity's known properties
    // happens later in QueryBuilderVisitor.
    try {
        new Parser('name eq')->parse();
        expect(false)->toBeTrue('expected ODataParseException');
    } catch (ODataParseException $e) {
        expect($e->getMessage())->toContain('position');
    }
});

// ── STA-010b: $expand grammar ────────────────────────────────────────────

it('parses a single navigation as one ExpandItem', function (): void {
    $items = Parser::parseExpand('Datastreams');
    expect($items)->toHaveCount(1);
    expect($items[0])->toBeInstanceOf(ExpandItem::class);
    expect($items[0]->head())->toBe('Datastreams');
    expect($items[0]->options)->toBe([]);
});

it('parses a comma-separated $expand list', function (): void {
    $items = Parser::parseExpand('Datastreams,Locations,HistoricalLocations');
    expect($items)->toHaveCount(3);
    expect($items[0]->head())->toBe('Datastreams');
    expect($items[1]->head())->toBe('Locations');
    expect($items[2]->head())->toBe('HistoricalLocations');
});

it('parses inner options with the semicolon separator', function (): void {
    $items = Parser::parseExpand('Datastreams($top=10;$skip=5)');
    expect($items[0]->options)->toHaveKey('top');
    expect($items[0]->options['top'])->toBe(10);
    expect($items[0]->options)->toHaveKey('skip');
    expect($items[0]->options['skip'])->toBe(5);
});

it('parses an inner $filter expression and keeps the AST node', function (): void {
    $items = Parser::parseExpand("Datastreams(\$filter=name eq 'X')");
    expect($items[0]->options)->toHaveKey('filter');
    expect($items[0]->options['filter'])->toBeInstanceOf(BinaryOp::class);
});

it('parses a $count=true inner option', function (): void {
    $items = Parser::parseExpand('Datastreams($count=true)');
    expect($items[0]->options['count'])->toBeTrue();
});

it('parses a nested $expand', function (): void {
    $items = Parser::parseExpand('Datastreams($expand=Sensor)');
    expect($items[0]->options['expand'])->toHaveCount(1);
    expect($items[0]->options['expand'][0]->head())->toBe('Sensor');
});

it('parses a multi-segment expand path', function (): void {
    $items = Parser::parseExpand('Datastreams/Sensor');
    expect($items[0]->path)->toBe(['Datastreams', 'Sensor']);
});

it('parses $select inside expand into the item options', function (): void {
    $items = Parser::parseExpand('Datastreams($select=name)');
    expect($items[0]->options)->toHaveKey('select');
    expect($items[0]->options['select'])->toBe(['name']);
});

it('parses @iot.id annotations inside a nested $select', function (): void {
    $items = Parser::parseExpand('Sensor($select=@iot.id,name)');
    expect($items[0]->options['select'])->toBe(['@iot.id', 'name']);
});

it('accepts $orderby inside expand syntactically (deferred semantics)', function (): void {
    $items = Parser::parseExpand('Datastreams($orderby=id desc)');
    expect($items[0]->options)->toHaveKey('orderby');
    expect($items[0]->options['orderby'][0])->toBe(['property' => 'id', 'direction' => 'desc']);
});

it('rejects an empty $expand', function (): void {
    expect(fn (): array => Parser::parseExpand(''))
        ->toThrow(ODataParseException::class);
});

it('rejects a malformed inner option (missing =)', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($top 10)'))
        ->toThrow(ODataParseException::class);
});

it('rejects an unknown inner option', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($whatever=1)'))
        ->toThrow(ODataParseException::class);
});

it('rejects a duplicate inner option', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($top=1;$top=2)'))
        ->toThrow(ODataParseException::class);
});

it('rejects a non-integer $top inside expand', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($top=-3)'))
        ->toThrow(ODataParseException::class);
});

it('rejects a non-boolean $count inside expand', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($count=1)'))
        ->toThrow(ODataParseException::class);
});

it('rejects an unclosed expand option group', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($top=1'))
        ->toThrow(ODataParseException::class);
});

it('rejects an empty inner $filter', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($filter=)'))
        ->toThrow(ODataParseException::class);
});

it('parses comma-separated $select inside expand', function (): void {
    $items = Parser::parseExpand('Datastreams($select=name,description)');
    expect($items[0]->options['select'])->toBe(['name', 'description']);
});

it('rejects $select with no identifier value', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($select=)'))
        ->toThrow(ODataParseException::class);
});

it('rejects $select with a malformed comma trail', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($select=name,)'))
        ->toThrow(ODataParseException::class);
});

it('parses comma-separated $orderby inside expand with explicit directions', function (): void {
    $items = Parser::parseExpand('Datastreams($orderby=id asc,name desc)');
    expect($items[0]->options['orderby'])->toBe([
        ['property' => 'id', 'direction' => 'asc'],
        ['property' => 'name', 'direction' => 'desc'],
    ]);
});

it('parses $orderby without explicit direction (defaults to asc)', function (): void {
    $items = Parser::parseExpand('Datastreams($orderby=id)');
    expect($items[0]->options['orderby'])->toBe([
        ['property' => 'id', 'direction' => 'asc'],
    ]);
});

it('rejects $orderby with no property', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams($orderby=)'))
        ->toThrow(ODataParseException::class);
});

it('rejects trailing tokens after $expand list', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams garbage'))
        ->toThrow(ODataParseException::class);
});

it('rejects $expand starting with a literal instead of identifier', function (): void {
    expect(fn (): array => Parser::parseExpand("'literal'"))
        ->toThrow(ODataParseException::class);
});

it('rejects $expand path with a trailing slash', function (): void {
    expect(fn (): array => Parser::parseExpand('Datastreams/'))
        ->toThrow(ODataParseException::class);
});

// ── STA-010 spatial follow-up: geo-function grammar ──────────────────────

it('parses a boolean geo-function as a FunctionCall primary', function (): void {
    $ast = new Parser("geo.intersects(location, geography'POINT(4.9 52.3)')")->parse();

    expect($ast)->toBeInstanceOf(FunctionCall::class);
    /** @var FunctionCall $ast */
    expect($ast->name)->toBe('geo.intersects');
    expect($ast->isBoolean())->toBeTrue();
    expect($ast->arguments)->toHaveCount(2);
    expect($ast->arguments[0])->toBeInstanceOf(PropertyRef::class);
    expect($ast->arguments[1])->toBeInstanceOf(GeoLiteral::class);
});

it('lower-cases the function name and accepts st_within/st_intersects', function (string $name): void {
    $ast = new Parser("{$name}(location, geography'POINT(4.9 52.3)')")->parse();

    expect($ast)->toBeInstanceOf(FunctionCall::class);
    /** @var FunctionCall $ast */
    expect($ast->name)->toBe(strtolower($name));
})->with(['st_within', 'ST_WITHIN', 'st_intersects', 'ST_Intersects']);

it('parses a SRID-qualified geography literal', function (): void {
    /** @var FunctionCall $ast */
    $ast = new Parser("geo.intersects(location, geography'SRID=4326;POINT(4.9 52.3)')")->parse();
    /** @var GeoLiteral $geo */
    $geo = $ast->arguments[1];

    expect($geo->srid)->toBe(4326);
    expect($geo->wkt)->toBe('POINT(4.9 52.3)');
    expect($geo->ewkt())->toBe('SRID=4326;POINT(4.9 52.3)');
});

it('defaults a bare WKT literal to SRID 4326', function (): void {
    /** @var FunctionCall $ast */
    $ast = new Parser("st_within(location, geometry'POINT(4.9 52.3)')")->parse();
    /** @var GeoLiteral $geo */
    $geo = $ast->arguments[1];

    expect($geo->srid)->toBe(4326);
    expect($geo->ewkt())->toBe('SRID=4326;POINT(4.9 52.3)');
});

it('parses geo.distance compared to a number into a comparison', function (): void {
    $ast = new Parser("geo.distance(location, geography'POINT(4.9 52.3)') lt 1000")->parse();

    expect($ast)->toBeInstanceOf(BinaryOp::class);
    /** @var BinaryOp $ast */
    expect($ast->operator)->toBe('lt');
    expect($ast->left)->toBeInstanceOf(FunctionCall::class);
    /** @var FunctionCall $call */
    $call = $ast->left;
    expect($call->name)->toBe('geo.distance');
    expect($call->isScalar())->toBeTrue();
    expect($ast->right)->toBeInstanceOf(Literal::class);
});

it('composes a geo-function primary with and/or', function (): void {
    $ast = new Parser("geo.intersects(location, geography'POINT(4.9 52.3)') and name eq 'X'")->parse();

    expect($ast)->toBeInstanceOf(BinaryOp::class);
    /** @var BinaryOp $ast */
    expect($ast->operator)->toBe('and');
    expect($ast->left)->toBeInstanceOf(FunctionCall::class);
});

it('rejects a bare scalar geo-function used as a boolean predicate', function (): void {
    expect(fn (): Node => new Parser("geo.distance(location, geography'POINT(4.9 52.3)')")->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects an unknown geo-function name at parse time', function (): void {
    expect(fn (): Node => new Parser("geo.touches(location, geography'POINT(4.9 52.3)')")->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects a missing paren after a geo-function name', function (): void {
    expect(fn (): Node => new Parser('st_within location')->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects an unterminated geography literal', function (): void {
    expect(fn (): Node => new Parser("geo.intersects(location, geography'POINT(4.9 52.3)")->parse())
        ->toThrow(ODataParseException::class);
});

it('rejects malformed WKT inside a geography literal', function (): void {
    expect(fn (): Node => new Parser("geo.intersects(location, geography'DROP TABLE things')")->parse())
        ->toThrow(ODataParseException::class);
});

// ── OGC § 9.3.3.5.1 string predicates (discussion #10) ───────────────────

it('parses substringof as a boolean FunctionCall primary', function (): void {
    $ast = new Parser("substringof('netatmo', name)")->parse();

    expect($ast)->toBeInstanceOf(FunctionCall::class);
    /** @var FunctionCall $ast */
    expect($ast->name)->toBe('substringof');
    expect($ast->isBoolean())->toBeTrue();
    expect($ast->isStringPredicate())->toBeTrue();
    expect($ast->arguments)->toHaveCount(2);
    expect($ast->arguments[0])->toBeInstanceOf(Literal::class);
    expect($ast->arguments[1])->toBeInstanceOf(PropertyRef::class);
});

it('parses the string predicates as boolean FunctionCall primaries', function (string $name): void {
    $ast = new Parser("{$name}(name, 'net')")->parse();

    expect($ast)->toBeInstanceOf(FunctionCall::class);
    /** @var FunctionCall $ast */
    expect($ast->name)->toBe($name);
    expect($ast->isBoolean())->toBeTrue();
    expect($ast->arguments[0])->toBeInstanceOf(PropertyRef::class);
    expect($ast->arguments[1])->toBeInstanceOf(Literal::class);
})->with(['startswith', 'endswith', 'contains']);

it('lower-cases a string-predicate function name', function (): void {
    /** @var FunctionCall $ast */
    $ast = new Parser("SubStringOf('netatmo', name)")->parse();

    expect($ast->name)->toBe('substringof');
});

it('composes a string predicate with and/or', function (): void {
    $ast = new Parser("substringof('netatmo', name) and id gt 5")->parse();

    expect($ast)->toBeInstanceOf(BinaryOp::class);
    /** @var BinaryOp $ast */
    expect($ast->operator)->toBe('and');
    expect($ast->left)->toBeInstanceOf(FunctionCall::class);
});

it('negates a string predicate with not', function (): void {
    $ast = new Parser("not contains(name, 'x')")->parse();

    expect($ast)->toBeInstanceOf(UnaryOp::class);
});
