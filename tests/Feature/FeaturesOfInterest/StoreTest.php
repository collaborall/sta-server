<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE features_of_interest RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('creates a FeatureOfInterest and returns 201 with Location header', function (): void {
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'name' => 'Catchment A',
        'description' => 'A freshly catchment basin',
        'encodingType' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
        'properties' => ['site' => 'A'],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['name'])->toBe('Catchment A');
    expect($body['description'])->toBe('A freshly catchment basin');
    expect($body['encodingType'])->toBe('application/geo+json');
    expect($body['feature']['type'])->toBe('Point');
    expect($body['feature']['coordinates'])->toBe([4.89, 52.37]);
    expect($body['properties'])->toBe(['site' => 'A']);
    expect($body)->toHaveKey('@iot.id');
    expect($body)->toHaveKey('@iot.selfLink');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/FeaturesOfInterest('.$id.')');

    expect(FeatureOfInterest::query()->find($id))->not->toBeNull();
})->group('integration');

it('returns STA-422 envelope when name is missing', function (): void {
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('returns STA-422 envelope when description is missing', function (): void {
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'name' => 'No description',
        'encodingType' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('description');
})->group('integration');

it('accepts application/vnd.geo+json encodingType (non-exclusive list)', function (): void {
    // regression for Geonovum testbed discussion #10 — § 8.2.8's list is
    // examples, not a closed enum.
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'name' => 'Vnd encoding',
        'description' => 'd',
        'encodingType' => 'application/vnd.geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(201);
    expect(sta($response)->body()['encodingType'])->toBe('application/vnd.geo+json');
})->group('integration');

it('returns STA-422 envelope when feature is missing', function (): void {
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'name' => 'No geometry',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('feature');
})->group('integration');

it('returns STA-422 envelope when feature lacks type', function (): void {
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'name' => 'Missing type',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'feature' => ['coordinates' => [4.89, 52.37]],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('feature.type');
})->group('integration');

it('returns STA-422 envelope when crs declares a non-4326 SRID', function (): void {
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'name' => 'Wrong SRID',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'feature' => [
            'type' => 'Point',
            'coordinates' => [4.89, 52.37],
            'crs' => ['type' => 'name', 'properties' => ['name' => 'EPSG:28992']],
        ],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('feature');
})->group('integration');

it('returns STA-422 envelope when geometry is malformed', function (): void {
    $response = $this->postJson('/v1.1/FeaturesOfInterest', [
        'name' => 'Malformed',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => 'not-an-array'],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
})->group('integration');
