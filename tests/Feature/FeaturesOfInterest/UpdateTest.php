<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE features_of_interest RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('PATCH updates only the supplied fields', function (): void {
    $foi = FeatureOfInterestFactory::create([
        'name' => 'Original',
        'description' => 'Original description',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
        'properties' => ['site' => 'A'],
    ]);

    $response = $this->patchJson('/v1.1/FeaturesOfInterest('.$foi->id.')', [
        'description' => 'Updated description',
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Original');
    expect($body['description'])->toBe('Updated description');
    expect($body['feature']['coordinates'])->toBe([4.89, 52.37]);
    expect($body['properties'])->toBe(['site' => 'A']);
})->group('integration');

it('PATCH can replace the geometry to a Polygon', function (): void {
    $foi = FeatureOfInterestFactory::create([
        'name' => 'Geom swap',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    $polygon = [
        'type' => 'Polygon',
        'coordinates' => [[
            [0.0, 0.0], [1.0, 0.0], [1.0, 1.0], [0.0, 1.0], [0.0, 0.0],
        ]],
    ];

    $response = $this->patchJson('/v1.1/FeaturesOfInterest('.$foi->id.')', [
        'feature' => $polygon,
    ]);

    $response->assertOk();
    expect(sta($response)->body()['feature']['type'])->toBe('Polygon');
    expect(sta($response)->body()['feature']['coordinates'])->toBe($polygon['coordinates']);
})->group('integration');

it('PATCH accepts application/vnd.geo+json encodingType (non-exclusive list)', function (): void {
    // regression for Geonovum testbed discussion #10.
    $foi = FeatureOfInterestFactory::create([
        'name' => 'Enc swap',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    $response = $this->patchJson('/v1.1/FeaturesOfInterest('.$foi->id.')', [
        'encodingType' => 'application/vnd.geo+json',
    ]);

    $response->assertOk();
    expect(sta($response)->body()['encodingType'])->toBe('application/vnd.geo+json');
})->group('integration');

it('PATCH on a missing entity returns STA-404', function (): void {
    $response = $this->patchJson('/v1.1/FeaturesOfInterest(999999)', ['name' => 'X']);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('PATCH with invalid name returns STA-422', function (): void {
    $foi = FeatureOfInterestFactory::create([
        'name' => 'X',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    $response = $this->patchJson('/v1.1/FeaturesOfInterest('.$foi->id.')', [
        'name' => '',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('PATCH with blank description returns STA-422 (OGC § 8.2.8 mandatory)', function (): void {
    $foi = FeatureOfInterestFactory::create([
        'name' => 'X',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    $response = $this->patchJson('/v1.1/FeaturesOfInterest('.$foi->id.')', [
        'description' => '',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('description');
})->group('integration');

it('PUT replaces all fields, resetting omitted nullable properties', function (): void {
    $foi = FeatureOfInterestFactory::create([
        'name' => 'Original',
        'description' => 'Old description',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
        'properties' => ['site' => 'A'],
    ]);

    $response = $this->putJson('/v1.1/FeaturesOfInterest('.$foi->id.')', [
        'name' => 'Replaced',
        'description' => 'Replaced description',
        'encodingType' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [5.0, 52.0]],
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Replaced');
    expect($body['description'])->toBe('Replaced description');
    expect($body['feature']['coordinates'])->toBe([5.0, 52.0]);
    // properties were omitted on PUT, reset to OGC Map {} shape
    expect($body['properties'])->toBe([]);
})->group('integration');

it('PUT without required name returns STA-422', function (): void {
    $foi = FeatureOfInterestFactory::create([
        'name' => 'X',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    $response = $this->putJson('/v1.1/FeaturesOfInterest('.$foi->id.')', [
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');
