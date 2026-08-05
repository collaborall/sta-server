<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, sensors RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('creates a Sensor and returns 201 with Location header', function (): void {
    $response = $this->postJson('/v1.1/Sensors', [
        'name' => 'TempSensor',
        'description' => 'A freshly created thermometer',
        'encodingType' => 'application/pdf',
        'metadata' => 'https://example.org/sensors/temp.pdf',
        'properties' => ['vendor' => 'Acme'],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['name'])->toBe('TempSensor');
    expect($body['description'])->toBe('A freshly created thermometer');
    expect($body['encodingType'])->toBe('application/pdf');
    expect($body['metadata'])->toBe('https://example.org/sensors/temp.pdf');
    expect($body['properties'])->toBe(['vendor' => 'Acme']);
    expect($body)->toHaveKey('@iot.id');
    expect($body)->toHaveKey('@iot.selfLink');
    expect($body)->toHaveKey('Datastreams@iot.navigationLink');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/Sensors('.$id.')');

    expect(Sensor::query()->find($id))->not->toBeNull();
})->group('integration');

it('accepts an inline JSON metadata blob', function (): void {
    $response = $this->postJson('/v1.1/Sensors', [
        'name' => 'InlineSensor',
        'description' => 'Inline JSON metadata',
        'encodingType' => 'application/json',
        'metadata' => '{"manufacturer":"Acme","model":"H1"}',
    ]);

    $response->assertStatus(201);
    expect(sta($response)->body()['metadata'])->toBe('{"manufacturer":"Acme","model":"H1"}');
})->group('integration');

it('accepts metadata as a JSON object and canonicalises it to text', function (): void {
    // reason: OGC § 8.2.5 types `metadata` by `encodingType`; for
    // `application/json` clients (and the FROST reference server) send an
    // inline object. Rejecting it with STA-422 was an interop gap reported in
    // Geonovum testbed discussion #10. The object is stored as canonical JSON.
    $response = $this->postJson('/v1.1/Sensors', [
        'name' => 'Dummy fill-level sensor DUMMY-1 1.0.0',
        'description' => 'Vendor-supplied fill-level sensor',
        'encodingType' => 'application/json',
        'metadata' => [
            'model' => 'DUMMY-1',
            'firmware_version' => '1.0.0',
        ],
    ]);

    $response->assertStatus(201);
    expect(sta($response)->body()['metadata'])
        ->toBe('{"model":"DUMMY-1","firmware_version":"1.0.0"}');

    $id = sta($response)->iotId();
    expect(Sensor::query()->findOrFail($id)->metadata)
        ->toBe('{"model":"DUMMY-1","firmware_version":"1.0.0"}');
})->group('integration');

it('returns STA-422 envelope when name is missing', function (): void {
    $response = $this->postJson('/v1.1/Sensors', [
        'description' => 'd',
        'encodingType' => 'application/pdf',
        'metadata' => 'm',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('returns STA-422 envelope when description is missing', function (): void {
    $response = $this->postJson('/v1.1/Sensors', [
        'name' => 'NoDesc',
        'encodingType' => 'application/pdf',
        'metadata' => 'm',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('description');
})->group('integration');

it('returns STA-422 envelope when encodingType is missing', function (): void {
    $response = $this->postJson('/v1.1/Sensors', [
        'name' => 'NoEnc',
        'description' => 'd',
        'metadata' => 'm',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('encodingType');
})->group('integration');

it('returns STA-422 envelope when metadata is missing', function (): void {
    $response = $this->postJson('/v1.1/Sensors', [
        'name' => 'NoMeta',
        'description' => 'd',
        'encodingType' => 'application/pdf',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('metadata');
})->group('integration');

it('accepts a non-standard encodingType (§ 8.2.5 list is non-exclusive)', function (): void {
    // reason: the media-type list is examples, not a closed enum — see
    // Geonovum testbed discussion #10. Any non-empty string is accepted.
    $response = $this->postJson('/v1.1/Sensors', [
        'name' => 'CustomEnc',
        'description' => 'd',
        'encodingType' => 'application/geo+json',
        'metadata' => 'm',
    ]);

    $response->assertStatus(201);
    expect(sta($response)->body()['encodingType'])->toBe('application/geo+json');
})->group('integration');
