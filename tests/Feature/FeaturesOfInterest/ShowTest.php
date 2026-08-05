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

it('returns a single FeatureOfInterest in the OGC entity envelope', function (): void {
    $foi = FeatureOfInterestFactory::create([
        'name' => 'Catchment A',
        'description' => 'Hydrological catchment basin A',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.89, 52.37]],
        'properties' => ['site' => 'A'],
    ]);

    $response = $this->getJson('/v1.1/FeaturesOfInterest('.$foi->id.')');

    $response->assertOk();
    $body = sta($response)->body();

    $id = (int) $foi->id;
    expect(sta($response)->iotId())->toBe($id);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/FeaturesOfInterest('.$id.')');
    expect($body['name'])->toBe('Catchment A');
    expect($body['description'])->toBe('Hydrological catchment basin A');
    expect($body['encodingType'])->toBe('application/geo+json');
    expect($body['feature']['type'])->toBe('Point');
    expect($body['feature']['coordinates'])->toBe([4.89, 52.37]);
    expect($body['properties'])->toBe(['site' => 'A']);
    expect($body['Observations@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/FeaturesOfInterest('.$id.')/Observations');
})->group('integration');

it('returns STA-404 envelope when the FeatureOfInterest does not exist', function (): void {
    $response = $this->getJson('/v1.1/FeaturesOfInterest(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('FeaturesOfInterest(999999)');
})->group('integration');

it('rejects malformed ids at the routing layer', function (): void {
    $response = $this->getJson('/v1.1/FeaturesOfInterest(abc)');

    $response->assertStatus(405);
})->group('integration');
