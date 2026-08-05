<?php

declare(strict_types=1);
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, observed_properties RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('returns a single ObservedProperty in the OGC entity envelope', function (): void {
    $observedProperty = ObservedPropertyFactory::create([
        'name' => 'AirTemperature',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'Temperature of the surrounding air',
        'properties' => ['unit' => 'K'],
    ]);

    $response = $this->getJson('/v1.1/ObservedProperties('.$observedProperty->id.')');

    $response->assertOk();
    $body = sta($response)->body();

    $id = (int) $observedProperty->id;
    expect(sta($response)->iotId())->toBe($id);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/ObservedProperties('.$id.')');
    expect($body['name'])->toBe('AirTemperature');
    expect($body['definition'])->toBe('http://qudt.org/vocab/quantitykind/AirTemperature');
    expect($body['description'])->toBe('Temperature of the surrounding air');
    expect($body['properties'])->toBe(['unit' => 'K']);
    expect($body['Datastreams@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/ObservedProperties('.$id.')/Datastreams');
})->group('integration');

it('exposes a Datastreams link that resolves to the (empty) collection', function (): void {
    // OGC 15-078r6 § 8.2.6 navigation properties — the Datastreams link is
    // mandatory on every ObservedProperty response. STA-005 wired the nested
    // path; the link now returns an OGC empty collection envelope rather
    // than 404 (forward-going contract after STA-005).
    $observedProperty = ObservedPropertyFactory::create([
        'name' => 'NavLinkGuard',
        'definition' => 'https://example.org/vocab/x',
        'description' => 'd',
    ]);

    $body = sta($this->getJson('/v1.1/ObservedProperties('.$observedProperty->id.')'))->body();

    expect($body['Datastreams@iot.navigationLink'])->toBeString();
    expect($body['Datastreams@iot.navigationLink'])->toContain('/ObservedProperties('.$observedProperty->id.')/Datastreams');

    $hit = $this->getJson('/v1.1/ObservedProperties('.$observedProperty->id.')/Datastreams');
    $hit->assertOk();
    $hitBody = sta($hit)->body();
    expect($hitBody['@iot.count'])->toBe(0);
    expect($hitBody['value'])->toBeArray()->toBeEmpty();
})->group('integration');

it('returns STA-404 envelope when the ObservedProperty does not exist', function (): void {
    $response = $this->getJson('/v1.1/ObservedProperties(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('ObservedProperties(999999)');
})->group('integration');

it('rejects non-numeric ids at the routing layer', function (): void {
    $response = $this->getJson('/v1.1/ObservedProperties(abc)');

    $response->assertStatus(405);
})->group('integration');
