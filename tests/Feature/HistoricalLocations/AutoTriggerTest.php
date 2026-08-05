<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE historical_location_locations, historical_locations, thing_locations, locations, things RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/*
 * OGC 15-078r6 § 8.2.3 — mutating a Thing's Locations creates a
 * HistoricalLocation row. The trigger lives on the `thing_locations` pivot
 * observer (docs/adr/0009). These tests pin attach/detach/sync semantics
 * plus the idempotency rule.
 */

it('creates a HistoricalLocation when a Location is attached to a Thing', function (): void {
    $thing = ThingFactory::create(['name' => 'A']);
    $location = LocationFactory::create([
        'name' => 'L1',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    $thing->locations()->attach($location->id);

    expect(HistoricalLocation::query()->where('thing_id', $thing->id)->count())->toBe(1);

    /** @var HistoricalLocation $snapshot */
    $snapshot = HistoricalLocation::query()
        ->with('locations')
        ->where('thing_id', $thing->id)
        ->first();
    expect($snapshot->locations)->toHaveCount(1);
    expect($snapshot->locations->first()?->id)->toBe($location->id);
})->group('integration');

it('creates a HistoricalLocation when a Location is detached', function (): void {
    $thing = ThingFactory::create(['name' => 'B']);
    $location = LocationFactory::create([
        'name' => 'L2',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);
    $thing->locations()->attach($location->id);

    // wait at least a second to escape the idempotency window
    sleep(1);

    $thing->locations()->detach($location->id);

    // attach=1 row, detach=1 row (now the Thing has no Locations, but the
    // snapshot still records the moment of change)
    expect(HistoricalLocation::query()->where('thing_id', $thing->id)->count())->toBe(2);
})->group('integration');

it('collapses sync within the same second into a single HistoricalLocation row', function (): void {
    $thing = ThingFactory::create(['name' => 'C']);
    $locA = LocationFactory::create([
        'name' => 'LA',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);
    $locB = LocationFactory::create([
        'name' => 'LB',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [5.0, 53.0]],
    ]);

    $thing->locations()->sync([$locA->id, $locB->id]);

    // Idempotency rule from ADR-0009: any number of pivot rows inserted in
    // the same (thing_id, second) collapses into ONE HistoricalLocation row.
    expect(HistoricalLocation::query()->where('thing_id', $thing->id)->count())->toBe(1);

    /** @var HistoricalLocation $snapshot */
    $snapshot = HistoricalLocation::query()
        ->with('locations')
        ->where('thing_id', $thing->id)
        ->first();
    expect($snapshot->locations)->toHaveCount(2);
})->group('integration');

it('survives sync that both attaches and detaches in the same second', function (): void {
    $thing = ThingFactory::create(['name' => 'D']);
    $locA = LocationFactory::create([
        'name' => 'LA',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);
    $locB = LocationFactory::create([
        'name' => 'LB',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [5.0, 53.0]],
    ]);

    $thing->locations()->attach($locA->id);
    $thing->locations()->sync([$locB->id]); // detach A, attach B

    // ADR-0009 idempotency rule: every pivot mutation that lands in the
    // same `(thing_id, startOfSecond)` bucket reuses the same
    // HistoricalLocation row. The attach + sync in this test all fall in
    // the same second by construction. A regression in the dedupe path
    // would produce 2+ rows here.
    expect(HistoricalLocation::query()->where('thing_id', $thing->id)->count())->toBe(1);
})->group('integration');

it('records two HistoricalLocations when attach calls straddle a second boundary', function (): void {
    $thing = ThingFactory::create(['name' => 'E']);
    $locA = LocationFactory::create([
        'name' => 'LA',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);
    $locB = LocationFactory::create([
        'name' => 'LB',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [5.0, 53.0]],
    ]);

    // Align to just before the next second tick so the first attach
    // lands at <second>.xxx and the second attach lands at <second+1>.xxx.
    // Pins the documented negative consequence in ADR-0009: the one-second
    // bucket has a boundary, and an `attach` burst that straddles it
    // produces two HistoricalLocation rows for one logical burst.
    $now = microtime(true);
    $msIntoSecond = (int) (($now - floor($now)) * 1000);
    $sleepUs = (1000 - $msIntoSecond + 50) * 1000; // 50ms past the next tick
    usleep($sleepUs);

    $thing->locations()->attach($locA->id);
    usleep(1_000_000); // cross one full second so the next attach is in a new bucket
    $thing->locations()->attach($locB->id);

    expect(HistoricalLocation::query()->where('thing_id', $thing->id)->count())->toBe(2);
})->group('integration');
