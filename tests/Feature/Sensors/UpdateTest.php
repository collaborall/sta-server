<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, sensors RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('PATCH updates only the supplied fields', function (): void {
    $sensor = SensorFactory::create([
        'name' => 'Original',
        'description' => 'Original description',
        'encoding_type' => 'application/pdf',
        'metadata' => 'https://example.org/s.pdf',
        'properties' => ['vendor' => 'Acme'],
    ]);

    $response = $this->patchJson('/v1.1/Sensors('.$sensor->id.')', [
        'description' => 'Updated description',
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Original');
    expect($body['description'])->toBe('Updated description');
    expect($body['encodingType'])->toBe('application/pdf');
    expect($body['metadata'])->toBe('https://example.org/s.pdf');
    expect($body['properties'])->toBe(['vendor' => 'Acme']);
})->group('integration');

it('PATCH can swap encodingType and metadata together', function (): void {
    $sensor = SensorFactory::create([
        'name' => 'EncSwap',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'https://example.org/s.pdf',
    ]);

    $response = $this->patchJson('/v1.1/Sensors('.$sensor->id.')', [
        'encodingType' => 'application/json',
        'metadata' => '{"model":"v2"}',
    ]);

    $response->assertOk();
    expect(sta($response)->body()['encodingType'])->toBe('application/json');
    expect(sta($response)->body()['metadata'])->toBe('{"model":"v2"}');
})->group('integration');

it('PATCH accepts metadata as a JSON object', function (): void {
    // reason: same interop fix as StoreTest — a JSON object is accepted for
    // `metadata` and canonicalised to JSON text (discussion #10).
    $sensor = SensorFactory::create([
        'name' => 'ObjMeta',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'https://example.org/s.pdf',
    ]);

    $response = $this->patchJson('/v1.1/Sensors('.$sensor->id.')', [
        'encodingType' => 'application/json',
        'metadata' => ['model' => 'v2', 'firmware_version' => '1.0.0'],
    ]);

    $response->assertOk();
    expect(sta($response)->body()['metadata'])
        ->toBe('{"model":"v2","firmware_version":"1.0.0"}');
})->group('integration');

it('PATCH on a missing entity returns STA-404', function (): void {
    $response = $this->patchJson('/v1.1/Sensors(999999)', ['name' => 'X']);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('PATCH with invalid name returns STA-422', function (): void {
    $sensor = SensorFactory::create([
        'name' => 'X',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'm',
    ]);

    $response = $this->patchJson('/v1.1/Sensors('.$sensor->id.')', [
        'name' => '',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('PATCH accepts a non-standard encodingType (list is non-exclusive)', function (): void {
    // reason: media-type list is examples, not a closed enum — discussion #10.
    $sensor = SensorFactory::create([
        'name' => 'X',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'm',
    ]);

    $response = $this->patchJson('/v1.1/Sensors('.$sensor->id.')', [
        'encodingType' => 'application/x-custom-sensorml',
    ]);

    $response->assertOk();
    expect(sta($response)->body()['encodingType'])->toBe('application/x-custom-sensorml');
})->group('integration');

it('PUT replaces all fields, resetting omitted nullable properties', function (): void {
    $sensor = SensorFactory::create([
        'name' => 'Original',
        'description' => 'Old description',
        'encoding_type' => 'application/pdf',
        'metadata' => 'old',
        'properties' => ['vendor' => 'Acme'],
    ]);

    $response = $this->putJson('/v1.1/Sensors('.$sensor->id.')', [
        'name' => 'Replaced',
        'description' => 'Replaced description',
        'encodingType' => 'application/json',
        'metadata' => '{"new":true}',
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Replaced');
    expect($body['description'])->toBe('Replaced description');
    expect($body['encodingType'])->toBe('application/json');
    expect($body['metadata'])->toBe('{"new":true}');
    // properties were omitted on PUT, reset to OGC Map {} shape
    expect($body['properties'])->toBe([]);
})->group('integration');

it('PUT without required name returns STA-422', function (): void {
    $sensor = SensorFactory::create([
        'name' => 'X',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'm',
    ]);

    $response = $this->putJson('/v1.1/Sensors('.$sensor->id.')', [
        'description' => 'd',
        'encodingType' => 'application/pdf',
        'metadata' => 'm',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('PUT on a missing entity returns STA-404', function (): void {
    $response = $this->putJson('/v1.1/Sensors(999999)', [
        'name' => 'X',
        'description' => 'd',
        'encodingType' => 'application/pdf',
        'metadata' => 'm',
    ]);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');
