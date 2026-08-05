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

it('returns a single Sensor in the OGC entity envelope', function (): void {
    $sensor = SensorFactory::create([
        'name' => 'PressureSensor',
        'description' => 'Barometric pressure sensor',
        'encoding_type' => 'application/pdf',
        'metadata' => 'https://example.org/sensors/pressure.pdf',
        'properties' => ['range' => '0-1000hPa'],
    ]);

    $response = $this->getJson('/v1.1/Sensors('.$sensor->id.')');

    $response->assertOk();
    $body = sta($response)->body();

    $id = (int) $sensor->id;
    expect(sta($response)->iotId())->toBe($id);
    expect(sta($response)->iotSelfLink())->toBe('http://localhost/v1.1/Sensors('.$id.')');
    expect($body['name'])->toBe('PressureSensor');
    expect($body['description'])->toBe('Barometric pressure sensor');
    expect($body['encodingType'])->toBe('application/pdf');
    expect($body['metadata'])->toBe('https://example.org/sensors/pressure.pdf');
    expect($body['properties'])->toBe(['range' => '0-1000hPa']);
    expect($body['Datastreams@iot.navigationLink'])
        ->toBe('http://localhost/v1.1/Sensors('.$id.')/Datastreams');
})->group('integration');

it('exposes a Datastreams link that resolves to the (empty) collection', function (): void {
    // OGC 15-078r6 § 8.2.5 navigation properties — the Datastreams link is
    // mandatory on every Sensor response. STA-005 wired the nested path;
    // the link now returns an OGC empty collection envelope rather than
    // 404 (forward-going contract after STA-005).
    $sensor = SensorFactory::create([
        'name' => 'NavLinkGuard',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'm',
    ]);

    $body = sta($this->getJson('/v1.1/Sensors('.$sensor->id.')'))->body();

    expect($body['Datastreams@iot.navigationLink'])->toBeString();
    expect($body['Datastreams@iot.navigationLink'])->toContain('/Sensors('.$sensor->id.')/Datastreams');

    $hit = $this->getJson('/v1.1/Sensors('.$sensor->id.')/Datastreams');
    $hit->assertOk();
    $hitBody = sta($hit)->body();
    expect($hitBody['@iot.count'])->toBe(0);
    expect($hitBody['value'])->toBeArray()->toBeEmpty();
})->group('integration');

it('returns STA-404 envelope when the Sensor does not exist', function (): void {
    $response = $this->getJson('/v1.1/Sensors(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Sensors(999999)');
})->group('integration');

it('rejects non-numeric ids at the routing layer', function (): void {
    $response = $this->getJson('/v1.1/Sensors(abc)');

    $response->assertStatus(405);
})->group('integration');
