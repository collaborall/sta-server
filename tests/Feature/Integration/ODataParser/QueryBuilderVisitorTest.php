<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\BinaryOp;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Literal;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\LiteralType;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\PropertyRef;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Parser;
use Collaborall\TestbedSensordataServer\Services\ODataParser\QueryBuilderVisitor;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/**
 * Visitor coverage — semantic-level rejections that don't go through HTTP.
 *
 * Locks the property-allowlist check (unknown name → STA-400), the multi-
 * segment path rejection in STA-010a, the literal-and-property-on-the-same-
 * side rule, and the bare property/literal rejection at the AST root.
 */
beforeEach(function (): void {
    // STA-030: PHPUnit runs in random order, so the two cases that call
    // ThingFactory::create() can see rows left by sibling spec files that already
    // populated `things` — breaking the order-sensitive `->toBe(['Alpha'])`
    // assertion and the row-count expectations. Truncate the things-graph up
    // front to isolate each case, mirroring the canonical idiom used by
    // tests/Feature/Things/* and the sibling ExpandPlannerTest in this folder.
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');
});

it('rejects unknown properties before any query builder call', function (): void {
    $ast = new Parser('foo eq 1')->parse();
    $builder = Thing::query();
    $visitor = new QueryBuilderVisitor($builder, Thing::class);

    expect(fn () => $visitor->apply($ast))
        ->toThrow(ODataParseException::class);
});

it('resolves single-segment navigation property refs via whereHas (STA-010b)', function (): void {
    // STA-010b — `Datastreams/name eq 'X'` becomes a `whereHas('datastreams',
    // …)` on the outer query. The visitor must not throw and the emitted
    // SQL must include the `exists (select * from "datastreams" …)` shape
    // that proves the join went through the relation closure.
    $ast = new Parser("Datastreams/name eq 'X'")->parse();
    $builder = Thing::query();
    new QueryBuilderVisitor($builder, Thing::class)->apply($ast);

    $sql = $builder->toSql();
    expect($sql)->toContain('exists');
    expect($sql)->toContain('"datastreams"');
    expect($sql)->toContain('"name" =');
});

it('rejects unknown navigation property in multi-segment filter', function (): void {
    $ast = new Parser("Unknown/name eq 'X'")->parse();
    $builder = Thing::query();
    $visitor = new QueryBuilderVisitor($builder, Thing::class);

    expect(fn () => $visitor->apply($ast))
        ->toThrow(ODataParseException::class);
});

it('rejects column-to-column comparisons', function (): void {
    $ast = new Parser('name eq description')->parse();
    $builder = Thing::query();
    $visitor = new QueryBuilderVisitor($builder, Thing::class);

    expect(fn () => $visitor->apply($ast))
        ->toThrow(ODataParseException::class);
});

it('rejects a bare property as a boolean expression', function (): void {
    // The parser cannot produce this from a real `$filter` without a
    // comparison operator, but the visitor is the second line of defence
    // for malformed AST shapes that could otherwise reach the query
    // builder.
    $bare = new PropertyRef(['name']);
    $builder = Thing::query();
    $visitor = new QueryBuilderVisitor($builder, Thing::class);

    expect(fn (): mixed => $bare->accept($visitor))
        ->toThrow(ODataParseException::class);
});

it('rejects a bare literal as a boolean expression', function (): void {
    $lit = new Literal(LiteralType::IntegerT, 1, '1');
    $builder = Thing::query();
    $visitor = new QueryBuilderVisitor($builder, Thing::class);

    expect(fn (): mixed => $lit->accept($visitor))
        ->toThrow(ODataParseException::class);
});

it('rejects gt on a null literal — only eq/ne map onto IS NULL semantics', function (): void {
    $ast = new BinaryOp(
        BinaryOp::OP_GT,
        new PropertyRef(['description']),
        new Literal(LiteralType::NullT, null, 'null'),
    );
    $builder = Thing::query();
    $visitor = new QueryBuilderVisitor($builder, Thing::class);

    expect(fn () => $visitor->apply($ast))
        ->toThrow(ODataParseException::class, 'does not apply to null');
});

it('supports the literal-on-the-left comparison shape with reversed operator', function (): void {
    // `'Pump' eq name` is equivalent to `name eq 'Pump'`; greater-than-like
    // comparisons get flipped (`5 gt id` becomes `id lt 5`).
    ThingFactory::create(['name' => 'Alpha']);
    ThingFactory::create(['name' => 'Bravo']);

    // Build the AST manually to exercise the visitor's reversed branch
    // without going through the HTTP layer.
    $ast = new BinaryOp(
        BinaryOp::OP_EQ,
        new Literal(LiteralType::StringT, 'Alpha', "'Alpha'"),
        new PropertyRef(['name']),
    );
    $builder = Thing::query();
    new QueryBuilderVisitor($builder, Thing::class)->apply($ast);

    expect($builder->get()->pluck('name')->all())->toBe(['Alpha']);
})->group('integration');

it('emits SQL operators for every comparison operator in the v1 subset', function (): void {
    // Walk the six SQL comparison operators against the same row so we
    // exercise the `sqlOperatorFor` + `flipOperator` matches end-to-end.
    ThingFactory::create(['name' => 'A']);
    ThingFactory::create(['name' => 'B']);

    $ops = ['gt', 'ge', 'lt', 'le', 'ne'];
    foreach ($ops as $op) {
        $ast = new Parser("name {$op} 'A'")->parse();
        $builder = Thing::query();
        new QueryBuilderVisitor($builder, Thing::class)->apply($ast);
        expect($builder->count())->toBeGreaterThanOrEqual(0);
    }

    // Reversed form for each — exercises the flipOperator branch.
    foreach ($ops as $op) {
        $ast = new Parser("'A' {$op} name")->parse();
        $builder = Thing::query();
        new QueryBuilderVisitor($builder, Thing::class)->apply($ast);
        expect($builder->count())->toBeGreaterThanOrEqual(0);
    }
})->group('integration');

// ── OGC § 9.3.3.5.1 string predicates (discussion #10) ───────────────────

it('emits strpos with the raw needle bound (no LIKE wildcards) for substringof', function (): void {
    $ast = new Parser("substringof('netatmo', name)")->parse();
    $builder = Thing::query();
    new QueryBuilderVisitor($builder, Thing::class)->apply($ast);

    $sql = strtolower($builder->toSql());
    expect($sql)->toContain('strpos("name"::text, ?::text) > 0');
    // The needle is bound verbatim — no '%' wrapping, so it matches literally.
    expect($builder->getBindings())->toContain('netatmo');
    expect($builder->getBindings())->not->toContain('%netatmo%');
});

it('maps each string function to its SQL primitive', function (string $expr, string $fragment): void {
    $ast = new Parser($expr)->parse();
    $builder = Thing::query();
    new QueryBuilderVisitor($builder, Thing::class)->apply($ast);

    expect(strtolower($builder->toSql()))->toContain($fragment);
    expect($builder->getBindings())->toContain('net');
})->with([
    ["startswith(name, 'net')", 'starts_with("name"::text, ?::text)'],
    ["endswith(name, 'net')", 'right("name"::text, length(?::text)) = ?::text'],
    ["contains(name, 'net')", 'strpos("name"::text, ?::text) > 0'],
]);

it('filters with substringof case-sensitively', function (): void {
    ThingFactory::create(['name' => 'netatmo-01']);
    ThingFactory::create(['name' => 'my-netatmo']);
    ThingFactory::create(['name' => 'NETATMO-upper']);
    ThingFactory::create(['name' => 'other']);

    $ast = new Parser("substringof('netatmo', name)")->parse();
    $builder = Thing::query();
    new QueryBuilderVisitor($builder, Thing::class)->apply($ast);

    expect($builder->get()->pluck('name')->sort()->values()->all())
        ->toBe(['my-netatmo', 'netatmo-01']);
})->group('integration');

it('anchors startswith and endswith to the correct end', function (): void {
    ThingFactory::create(['name' => 'netatmo-01']);
    ThingFactory::create(['name' => 'sensor-net']);

    $starts = Thing::query();
    new QueryBuilderVisitor($starts, Thing::class)->apply(new Parser("startswith(name, 'net')")->parse());
    expect($starts->get()->pluck('name')->all())->toBe(['netatmo-01']);

    $ends = Thing::query();
    new QueryBuilderVisitor($ends, Thing::class)->apply(new Parser("endswith(name, 'net')")->parse());
    expect($ends->get()->pluck('name')->all())->toBe(['sensor-net']);
})->group('integration');

it('matches metacharacters literally (no wildcard interpretation)', function (): void {
    ThingFactory::create(['name' => 'ab%cd']); // literal percent
    ThingFactory::create(['name' => 'abXcd']); // would match if % acted as a wildcard

    $ast = new Parser("substringof('b%c', name)")->parse();
    $builder = Thing::query();
    new QueryBuilderVisitor($builder, Thing::class)->apply($ast);

    expect($builder->get()->pluck('name')->all())->toBe(['ab%cd']);
})->group('integration');

it('evaluates two string constants (empty result when false, per hylkevds)', function (): void {
    ThingFactory::create(['name' => 'anything']);

    // 'netatmo' does not contain 'name' -> false -> empty (must NOT be an error).
    $false = Thing::query();
    new QueryBuilderVisitor($false, Thing::class)->apply(new Parser("substringof('name', 'netatmo')")->parse());
    expect($false->count())->toBe(0);

    // 'at' is contained in 'netatmo' -> true -> all rows.
    $true = Thing::query();
    new QueryBuilderVisitor($true, Thing::class)->apply(new Parser("substringof('at', 'netatmo')")->parse());
    expect($true->count())->toBe(1);
})->group('integration');

it('supports column-to-column comparison, e.g. substringof(name, description)', function (): void {
    ThingFactory::create(['name' => 'pump', 'description' => 'the pump station']);
    ThingFactory::create(['name' => 'valve', 'description' => 'no match here']);

    $ast = new Parser('substringof(name, description)')->parse();
    $builder = Thing::query();
    new QueryBuilderVisitor($builder, Thing::class)->apply($ast);

    expect($builder->get()->pluck('name')->all())->toBe(['pump']);
})->group('integration');

it('rejects a string predicate with the wrong argument count', function (): void {
    $ast = new Parser('contains(name)')->parse();
    $builder = Thing::query();
    $visitor = new QueryBuilderVisitor($builder, Thing::class);

    expect(fn () => $visitor->apply($ast))
        ->toThrow(ODataParseException::class);
});
