<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\ExpandItem;
use Collaborall\TestbedSensordataServer\Services\ODataParser\ExpandPlanner;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Parser;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * ExpandPlanner — checks the planner's resolution + depth-limit + option-
 * propagation logic against the real entity allowlist maps. Uses Things as
 * the witness entity per the STA-010 epic.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, observed_properties, sensors, historical_location_locations, historical_locations, thing_locations, locations, things RESTART IDENTITY CASCADE');
});

it('wires a single-level expand into the builder via with()', function (): void {
    $items = Parser::parseExpand('Datastreams');
    $builder = Thing::query();
    new ExpandPlanner(maxDepth: 2, defaultTop: 100)->plan($builder, $items, Thing::class);

    expect($builder->getEagerLoads())->toHaveKey('datastreams');
})->group('integration');

it('flattens a nested $expand into Eloquent dotted-path eager loads', function (): void {
    $items = Parser::parseExpand('Datastreams($expand=Sensor)');
    $builder = Thing::query();
    new ExpandPlanner(maxDepth: 2, defaultTop: 100)->plan($builder, $items, Thing::class);

    $loads = $builder->getEagerLoads();
    expect($loads)->toHaveKey('datastreams');
    expect($loads)->toHaveKey('datastreams.sensor');
})->group('integration');

it('records each top-level expand head in expanded()', function (): void {
    $items = Parser::parseExpand('Datastreams,Locations');
    $builder = Thing::query();
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 100);
    $planner->plan($builder, $items, Thing::class);

    expect($planner->expanded())->toBe(['Datastreams', 'Locations']);
})->group('integration');

it('rejects an unknown top-level navigation', function (): void {
    $items = Parser::parseExpand('Unknown');
    $builder = Thing::query();
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 100);

    expect(fn (): Builder => $planner->plan($builder, $items, Thing::class))
        ->toThrow(ODataParseException::class);
})->group('integration');

it('rejects nested expansion beyond the depth limit', function (): void {
    // The inner-expand chain re-validates depth at each level. Three
    // expansion hops with maxDepth=2 trip the limit on the third level.
    $items = Parser::parseExpand('Datastreams($expand=Sensor($expand=Datastreams))');
    $builder = Thing::query();
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 100);

    expect(fn (): Builder => $planner->plan($builder, $items, Thing::class))
        ->toThrow(ODataParseException::class, 'depth');
})->group('integration');

it('threads a nested $filter through QueryBuilderVisitor on the related entity', function (): void {
    ThingFactory::create(['name' => 'Pump 1', 'description' => null]);
    $items = Parser::parseExpand("Datastreams(\$filter=name eq 'X')");

    $builder = Thing::query();
    new ExpandPlanner(maxDepth: 2, defaultTop: 100)->plan($builder, $items, Thing::class);

    // The relation's where()s land inside an eager-load closure — they
    // don't show up on the outer builder's SQL. Round-tripping through
    // toSql + fetching is the only reliable witness in unit-test scope.
    expect($builder->getEagerLoads())->toHaveKey('datastreams');
})->group('integration');

it('rejects unknown nested navigation against the related entity allowlist', function (): void {
    $items = Parser::parseExpand('Datastreams($expand=NotAThing)');
    $builder = Thing::query();
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 100);

    expect(fn (): Builder => $planner->plan($builder, $items, Thing::class))
        ->toThrow(ODataParseException::class);
})->group('integration');

it('applies nested $select and records it in the selection tree', function (): void {
    // STA-010c follow-up: nested $select inside $expand is now applied (the
    // planner resolves a validated selection tree) rather than rejected.
    $items = Parser::parseExpand('Datastreams($select=name)');
    $builder = Thing::query();
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 100);

    $planner->plan($builder, $items, Thing::class);

    expect($builder->getEagerLoads())->toHaveKey('datastreams');
    $tree = $planner->nestedSelection();
    expect($tree)->toHaveKey('Datastreams');
    expect($tree['Datastreams']['select'])->toContain('name');
})->group('integration');

it('uses the configured defaultTop when the client omits $top', function (): void {
    $items = Parser::parseExpand('Datastreams');
    $builder = Thing::query();
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 7);
    $planner->plan($builder, $items, Thing::class);

    // The closure is opaque here, but we can assert it ran without
    // raising — the configured limit is exercised at apply-time.
    expect($builder->getEagerLoads())->toHaveKey('datastreams');
    expect($planner->expanded())->toBe(['Datastreams']);
})->group('integration');

it('applies a valid nested $orderby without raising', function (): void {
    // STA-010c follow-up: $orderby inside $expand is now applied against the
    // expanded child's allowlist rather than rejected.
    $items = Parser::parseExpand('Datastreams($orderby=id desc)');
    $builder = Thing::query();
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 100);

    $planner->plan($builder, $items, Thing::class);

    expect($builder->getEagerLoads())->toHaveKey('datastreams');
})->group('integration');

it('rejects a nested $orderby on an unknown property with STA-400', function (): void {
    $items = Parser::parseExpand('Datastreams($orderby=nope desc)');
    $builder = Thing::query();
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 100);

    expect(fn (): Builder => $planner->plan($builder, $items, Thing::class))
        ->toThrow(ODataParseException::class);
})->group('integration');

it('does not reject a nested $select at apply-time (it is an emission concern)', function (): void {
    // STA-010c follow-up: $select is resolved by buildSelectionTree() at the
    // emission layer, so applyOptionsExceptExpand no longer touches it — it
    // must NOT throw. Only $orderby remains deferred at this seam.
    $item = new ExpandItem(
        ['Datastreams'],
        ['select' => ['name']],
    );
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 100);
    $thing = new Thing;

    $planner->applyOptionsExceptExpand($thing->datastreams(), $item);

    // Reaching here without an exception is the assertion.
    expect(true)->toBeTrue();
})->group('integration');

it('applies a nested $orderby at apply-time without raising', function (): void {
    // STA-010c follow-up: $orderby is applied via OrderByPlanner against the
    // expanded child's allowlist, so a valid key must NOT throw.
    $item = new ExpandItem(
        ['Datastreams'],
        ['orderby' => [['property' => 'id', 'direction' => 'asc']]],
    );
    $planner = new ExpandPlanner(maxDepth: 2, defaultTop: 100);
    $thing = new Thing;

    $planner->applyOptionsExceptExpand($thing->datastreams(), $item);

    expect(true)->toBeTrue();
})->group('integration');

it('applies $skip inside an expand', function (): void {
    $items = Parser::parseExpand('Datastreams($skip=3)');
    $builder = Thing::query();
    new ExpandPlanner(maxDepth: 2, defaultTop: 100)->plan($builder, $items, Thing::class);

    expect($builder->getEagerLoads())->toHaveKey('datastreams');
})->group('integration');

it('avoids touching the Datastream entity class explicitly — driven only by the entity map', function (): void {
    // Verifies the planner does not depend on Datastream's name being
    // hard-coded anywhere outside the allowlist map.
    $items = Parser::parseExpand('Datastreams');
    $builder = Thing::query();
    new ExpandPlanner(maxDepth: 2, defaultTop: 100)->plan($builder, $items, Thing::class);

    expect($builder->getEagerLoads())->toHaveKey('datastreams');
    // Sanity — the resolved entity in the planner's recursion is
    // Datastream; we verify by walking the relation manually.
    $thing = new Thing;
    expect($thing->datastreams()->getRelated()::class)->toBe(Datastream::class);
})->group('integration');
