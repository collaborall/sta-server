<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, observed_properties RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('creates an ObservedProperty and returns 201 with Location header', function (): void {
    $response = $this->postJson('/v1.1/ObservedProperties', [
        'name' => 'AirTemperature',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'Ambient air temperature',
        'properties' => ['vocabulary' => 'QUDT'],
    ]);

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['name'])->toBe('AirTemperature');
    expect($body['definition'])->toBe('http://qudt.org/vocab/quantitykind/AirTemperature');
    expect($body['description'])->toBe('Ambient air temperature');
    expect($body['properties'])->toBe(['vocabulary' => 'QUDT']);
    expect($body)->toHaveKey('@iot.id');
    expect($body)->toHaveKey('@iot.selfLink');
    expect($body)->toHaveKey('Datastreams@iot.navigationLink');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/ObservedProperties('.$id.')');

    expect(ObservedProperty::query()->find($id))->not->toBeNull();
})->group('integration');

it('returns STA-422 envelope when name is missing', function (): void {
    $response = $this->postJson('/v1.1/ObservedProperties', [
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('returns STA-422 envelope when definition is missing', function (): void {
    $response = $this->postJson('/v1.1/ObservedProperties', [
        'name' => 'NoDef',
        'description' => 'd',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('definition');
})->group('integration');

it('returns STA-422 envelope when description is missing', function (): void {
    $response = $this->postJson('/v1.1/ObservedProperties', [
        'name' => 'NoDesc',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('description');
})->group('integration');

it('returns STA-422 envelope when definition is not a URI (no scheme)', function (): void {
    $response = $this->postJson('/v1.1/ObservedProperties', [
        'name' => 'BadDef',
        'definition' => 'not-a-url',
        'description' => 'd',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('definition');
})->group('integration');

it('accepts a urn: definition (any URI scheme, not just http/https)', function (): void {
    // reason: OGC § 8.2.6 — `definition` is a URI, not necessarily an http(s)
    // URL. URN-style vocabulary identifiers are valid (Geonovum testbed
    // discussion #10); the reference server accepts them too.
    $response = $this->postJson('/v1.1/ObservedProperties', [
        'name' => 'UrnDef',
        'definition' => 'urn:ogc:def:property:OGC:1.0:temperature',
        'description' => 'd',
    ]);

    $response->assertStatus(201);
    expect(sta($response)->body()['definition'])->toBe('urn:ogc:def:property:OGC:1.0:temperature');
})->group('integration');
