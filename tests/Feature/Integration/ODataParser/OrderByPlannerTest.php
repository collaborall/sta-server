<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\OrderByItem;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\OrderByList;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OrderByPlanner;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Parser;
use Illuminate\Database\Eloquent\Builder;

/**
 * OrderByPlanner unit checks. The planner mutates the Eloquent builder
 * with `orderBy($column, $direction)` calls — we inspect the underlying
 * Query Builder's `orders` array to verify the planner produced the
 * expected SQL fragments. Reading `orders` directly avoids hitting
 * Postgres in the unit tier (the planner contract is pure validation +
 * builder-mutation).
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
});

it('applies a single ascending sort', function (): void {
    $list = Parser::parseOrderBy('name asc');
    $builder = Thing::query();
    new OrderByPlanner()->apply($builder, $list, Thing::class);

    $orders = $builder->getQuery()->orders;
    expect($orders)->toBe([['column' => 'name', 'direction' => 'asc']]);
})->group('integration');

it('defaults the direction to asc when omitted', function (): void {
    $list = Parser::parseOrderBy('name');
    $builder = Thing::query();
    new OrderByPlanner()->apply($builder, $list, Thing::class);

    $orders = $builder->getQuery()->orders;
    expect($orders)->toBe([['column' => 'name', 'direction' => 'asc']]);
})->group('integration');

it('applies multiple sort keys in declaration order', function (): void {
    $list = Parser::parseOrderBy('name asc, id desc');
    $builder = Thing::query();
    new OrderByPlanner()->apply($builder, $list, Thing::class);

    $orders = $builder->getQuery()->orders;
    expect($orders)->toBe([
        ['column' => 'name', 'direction' => 'asc'],
        ['column' => 'id', 'direction' => 'desc'],
    ]);
})->group('integration');

it('resolves PascalCase OGC property names through the allowlist (camelCase → snake_case)', function (): void {
    // Observation::odataProperties maps `phenomenonTime` → `phenomenon_time`.
    $list = Parser::parseOrderBy('phenomenonTime desc');
    $builder = Observation::query();
    new OrderByPlanner()->apply($builder, $list, Observation::class);

    $orders = $builder->getQuery()->orders;
    expect($orders)->toBe([['column' => 'phenomenon_time', 'direction' => 'desc']]);
})->group('integration');

it('rejects an unknown property with STA-400 and target $orderby', function (): void {
    $list = Parser::parseOrderBy('foo asc');
    $builder = Thing::query();

    expect(fn (): Builder => new OrderByPlanner()->apply($builder, $list, Thing::class))
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$orderby');
            expect($e->getMessage())->toContain("'foo'");
        });
})->group('integration');

it('rejects an unknown direction at parse time', function (): void {
    expect(fn (): OrderByList => Parser::parseOrderBy('name xyz'))
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$orderby');
            expect($e->getMessage())->toContain("'asc' or 'desc'");
        });
});

it('rejects a nested $orderby path at parse time (RULES.md R5.4)', function (): void {
    expect(fn (): OrderByList => Parser::parseOrderBy('Datastream/name asc'))
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$orderby');
            expect($e->getMessage())->toContain('nested $orderby');
        });
});

it('rejects an empty $orderby at parse time', function (): void {
    expect(fn (): OrderByList => Parser::parseOrderBy(''))
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$orderby');
        });
});

it('rejects a malformed comma sequence at parse time', function (): void {
    expect(fn (): OrderByList => Parser::parseOrderBy('name,,id'))
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$orderby');
        });
});

it('rejects a trailing comma at parse time', function (): void {
    expect(fn (): OrderByList => Parser::parseOrderBy('name asc,'))
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$orderby');
        });
});

it('exposes the parsed direction via the OrderByItem AST', function (): void {
    $list = Parser::parseOrderBy('name DESC');

    expect($list->items)->toHaveCount(1);
    expect($list->items[0]->property)->toBe('name');
    expect($list->items[0]->direction)->toBe(OrderByItem::DESC);
});
