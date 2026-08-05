<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * Exercises the first OGC nested-path endpoint:
 *   GET /v1.1/Things({id})/Locations.
 *
 * Locks the contract documented in ADR-0008. Subsequent nested paths
 * (Things(1)/Datastreams, Datastreams(7)/Observations, etc.) reuse the same
 * macro and inherit the same shape.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE thing_locations, locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('returns Locations attached to a Thing via the many-to-many pivot', function (): void {
    $thing = ThingFactory::create(['name' => 'Vessel-A']);

    $locationA = LocationFactory::create([
        'name' => 'Pad A',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);
    $locationB = LocationFactory::create([
        'name' => 'Pad B',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [5.10, 52.10]],
    ]);

    $thing->locations()->attach([$locationA->id, $locationB->id]);

    $response = $this->getJson('/v1.1/Things('.$thing->id.')/Locations');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(2);

    $names = array_map(static fn (array $row): string => (string) $row['name'], sta($response)->value());
    expect($names)->toMatchArray(['Pad A', 'Pad B']);
})->group('integration');

it('returns an empty collection when the Thing has no Locations', function (): void {
    $thing = ThingFactory::create(['name' => 'Lonely']);

    $response = $this->getJson('/v1.1/Things('.$thing->id.')/Locations');

    $response->assertOk();
    $sta = sta($response);
    $body = $sta->body();
    expect($sta->iotCount())->toBe(0);
    expect($sta->value())->toBeArray()->toBeEmpty();
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('returns STA-404 when the parent Thing does not exist', function (): void {
    $response = $this->getJson('/v1.1/Things(999999)/Locations');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Things(999999)');
})->group('integration');

it('rejects malformed parent ids at the routing layer', function (): void {
    $response = $this->getJson('/v1.1/Things(abc)/Locations');

    $response->assertStatus(405);
})->group('integration');

it('resolves the named route via route() with the parent id', function (): void {
    $url = route('sensorthings.Things.Locations.index', ['id' => 42]);

    expect($url)->toEndWith('/v1.1/Things(42)/Locations');
})->group('integration');

it('resolves the Locations show named route', function (): void {
    $url = route('sensorthings.Locations.show', ['id' => 7]);

    expect($url)->toEndWith('/v1.1/Locations(7)');
})->group('integration');
