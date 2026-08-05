<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\SelectList;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Parser;
use Collaborall\TestbedSensordataServer\Services\ODataParser\SelectProjector;

/**
 * SelectProjector unit checks against the real entity allowlists.
 *
 * Witness entities: Thing (id/name/description) and Datastream (the widest
 * scalar surface). The projector's contract is pure-PHP — it does not
 * touch the database or the request stack — so no Postgres setup is
 * needed for these tests.
 */
it('keeps the named scalar properties', function (): void {
    $list = Parser::parseSelect('name,description');
    $kept = new SelectProjector()->project($list, Thing::class, expandedRelations: []);

    expect($kept)->toBe(['name', 'description']);
});

it('preserves declaration order', function (): void {
    $list = Parser::parseSelect('description,id,name');
    $kept = new SelectProjector()->project($list, Thing::class, expandedRelations: []);

    expect($kept)->toBe(['description', 'id', 'name']);
});

it('includes an expanded navigation name even when not in $select (OGC § 9.4.4)', function (): void {
    // `$expand` implies inclusion per OGC § 9.4.4 — the projector adds
    // the expanded relation to the kept set even if the client did not
    // name it in `$select`.
    $list = Parser::parseSelect('name');
    $kept = new SelectProjector()->project($list, Thing::class, expandedRelations: ['Datastreams']);

    expect($kept)->toBe(['name', 'Datastreams']);
});

it('keeps an expanded navigation when also named in $select', function (): void {
    $list = Parser::parseSelect('name,Datastreams');
    $kept = new SelectProjector()->project($list, Thing::class, expandedRelations: ['Datastreams']);

    expect($kept)->toBe(['name', 'Datastreams']);
});

it('accepts the @iot.id and @iot.selfLink control-information annotations', function (): void {
    $list = Parser::parseSelect('@iot.id,name,@iot.selfLink');
    $kept = new SelectProjector()->project($list, Thing::class, expandedRelations: []);

    expect($kept)->toBe(['@iot.id', 'name', '@iot.selfLink']);
});

it('rejects an unknown property with STA-400 and target $select', function (): void {
    $list = Parser::parseSelect('foo');

    expect(fn (): array => new SelectProjector()->project($list, Thing::class, expandedRelations: []))
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$select');
            expect($e->getMessage())->toContain("'foo'");
        });
});

it('rejects a nested $select path at parse time (RULES.md R5.4)', function (): void {
    expect(fn (): SelectList => Parser::parseSelect('Datastream/name'))
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$select');
            expect($e->getMessage())->toContain('nested $select');
        });
});

it('rejects an empty $select at parse time', function (): void {
    expect(fn (): SelectList => Parser::parseSelect(''))
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$select');
        });
});

it('accepts Datastream\'s widest scalar surface', function (): void {
    $list = Parser::parseSelect('name,description,observationType');
    $kept = new SelectProjector()->project($list, Datastream::class, expandedRelations: []);

    expect($kept)->toBe(['name', 'description', 'observationType']);
});
