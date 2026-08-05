<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * Locks the two write-path contracts introduced alongside the portal
 * camelCase migration:
 *   - deep insert (inline related entities) is rejected with STA-400 rather
 *     than silently stripped by validated();
 *   - `Locations: [{"@iot.id": N}]` link-by-reference attaches/syncs the
 *     Thing↔Location pivot (OGC § 8.2 navigation link-by-reference).
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('rejects a deep-insert Datastreams payload with STA-400 instead of stripping it', function (): void {
    $response = $this->postJson('/v1.1/Things', [
        'name' => 'WithInlineDatastream',
        'Datastreams' => [
            ['name' => 'inline ds', 'description' => 'should be rejected'],
        ],
    ]);

    $response->assertStatus(400);
    $sta = sta($response);
    expect($sta->errorCode())->toBe('STA-400');
    expect($sta->errorTarget())->toBe('Datastreams');
    expect(Thing::query()->count())->toBe(0);
})->group('integration');

it('rejects an inline Locations entity (not a pure @iot.id reference) with STA-400', function (): void {
    $response = $this->postJson('/v1.1/Things', [
        'name' => 'WithInlineLocation',
        'Locations' => [
            ['name' => 'inline loc', 'encodingType' => 'application/geo+json'],
        ],
    ]);

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('Locations');
    expect(Thing::query()->count())->toBe(0);
})->group('integration');

it('links existing Locations by @iot.id reference on create', function (): void {
    $locationA = LocationFactory::create(['name' => 'Ref A']);
    $locationB = LocationFactory::create(['name' => 'Ref B']);

    $response = $this->postJson('/v1.1/Things', [
        'name' => 'LinkedThing',
        'Locations' => [
            ['@iot.id' => $locationA->id],
            ['@iot.id' => $locationB->id],
        ],
    ]);

    $response->assertStatus(201);
    $id = sta($response)->iotId();

    $thing = Thing::query()->findOrFail($id);
    expect($thing->locations()->pluck('locations.id')->all())
        ->toEqualCanonicalizing([$locationA->id, $locationB->id]);
})->group('integration');

it('returns STA-422 when a linked Location does not exist', function (): void {
    $response = $this->postJson('/v1.1/Things', [
        'name' => 'BadRef',
        'Locations' => [
            ['@iot.id' => 999999],
        ],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(Thing::query()->count())->toBe(0);
})->group('integration');

it('syncs the Location pivot on PATCH', function (): void {
    $locationA = LocationFactory::create(['name' => 'A']);
    $locationB = LocationFactory::create(['name' => 'B']);
    $thing = ThingFactory::create(['name' => 'Patchable']);
    $thing->locations()->attach($locationA->id);

    $response = $this->patchJson('/v1.1/Things('.$thing->id.')', [
        'Locations' => [
            ['@iot.id' => $locationB->id],
        ],
    ]);

    $response->assertOk();
    expect($thing->fresh()?->locations()->pluck('locations.id')->all())
        ->toEqual([$locationB->id]);
})->group('integration');

it('clears the Location pivot on PUT when Locations is omitted', function (): void {
    $locationA = LocationFactory::create(['name' => 'A']);
    $thing = ThingFactory::create(['name' => 'Replaceable']);
    $thing->locations()->attach($locationA->id);

    $response = $this->putJson('/v1.1/Things('.$thing->id.')', [
        'name' => 'Replaced',
    ]);

    $response->assertOk();
    expect($thing->fresh()?->locations()->count())->toBe(0);
})->group('integration');
