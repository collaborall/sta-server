<?php

declare(strict_types=1);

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

it('returns the OGC collection envelope with zero locations', function (): void {
    $response = $this->getJson('/v1.1/Locations');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    expect($body)->toHaveKey('value');
    expect(sta($response)->value())->toBeArray()->toBeEmpty();
    expect(sta($response)->iotCount())->toBe(0);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('lists existing locations with @iot.id, @iot.selfLink and navigation links', function (): void {
    LocationFactory::create([
        'name' => 'Pump pad',
        'description' => 'Anchorage A',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
        'properties' => ['site' => 'A'],
    ]);
    LocationFactory::create([
        'name' => 'Other pad',
        'description' => null,
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [5.10, 52.10]],
        'properties' => null,
    ]);

    $response = $this->getJson('/v1.1/Locations');

    $response->assertOk();

    $value = sta($response)->value();
    expect(sta($response)->iotCount())->toBe(2);
    expect($value)->toHaveCount(2);
    expect($value[0])->toHaveKey('@iot.id');
    expect($value[0])->toHaveKey('@iot.selfLink');
    expect($value[0]['name'])->toBe('Pump pad');
    expect($value[0]['encodingType'])->toBe('application/geo+json');
    expect($value[0]['location']['type'])->toBe('Point');
    expect($value[0]['@iot.selfLink'])->toEndWith('/Locations('.$value[0]['@iot.id'].')');
    expect($value[0])->toHaveKey('Things@iot.navigationLink');
    expect($value[0])->toHaveKey('HistoricalLocations@iot.navigationLink');
})->group('integration');

it('emits @iot.nextLink when more pages exist', function (): void {
    for ($i = 0; $i < 5; $i++) {
        LocationFactory::create([
            'name' => "Loc-$i",
            'encoding_type' => 'application/geo+json',
            'location' => ['type' => 'Point', 'coordinates' => [4.89 + $i * 0.01, 52.37]],
        ]);
    }

    $response = $this->getJson('/v1.1/Locations?$top=2&$skip=0');

    $response->assertOk();
    $body = sta($response)->body();

    expect(sta($response)->iotCount())->toBe(5);
    expect(sta($response)->value())->toHaveCount(2);
    expect($body)->toHaveKey('@iot.nextLink');
    expect(sta($response)->iotNextLink())->toContain('$skip=2');
    expect(sta($response)->iotNextLink())->toContain('$top=2');
})->group('integration');

it('rejects a non-numeric $top with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Locations?$top=abc');

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$top');
})->group('integration');
