<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE thing_locations, locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('DELETE removes the entity and echoes @iot.id', function (): void {
    $location = LocationFactory::create([
        'name' => 'ToDelete',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);
    $id = (int) $location->id;

    $response = $this->deleteJson('/v1.1/Locations('.$id.')');

    $response->assertOk();
    expect(sta($response)->body())->toBe(['@iot.id' => $id]);

    expect(Location::query()->find($id))->toBeNull();
})->group('integration');

it('DELETE on a missing entity returns STA-404', function (): void {
    $response = $this->deleteJson('/v1.1/Locations(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Locations(999999)');
})->group('integration');
