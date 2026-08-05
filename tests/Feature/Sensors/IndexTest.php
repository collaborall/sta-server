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

it('returns the OGC collection envelope with zero sensors', function (): void {
    $response = $this->getJson('/v1.1/Sensors');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    expect($body)->toHaveKey('value');
    expect(sta($response)->value())->toBeArray()->toBeEmpty();
    expect(sta($response)->iotCount())->toBe(0);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('lists existing sensors with @iot.id, @iot.selfLink and navigation link', function (): void {
    SensorFactory::create([
        'name' => 'TempSensor',
        'description' => 'A thermometer',
        'encoding_type' => 'application/pdf',
        'metadata' => 'https://example.org/sensors/temp.pdf',
        'properties' => ['vendor' => 'Acme'],
    ]);
    SensorFactory::create([
        'name' => 'HumiditySensor',
        'description' => 'A hygrometer',
        'encoding_type' => 'application/json',
        'metadata' => '{"manufacturer":"Acme","model":"H1"}',
        'properties' => null,
    ]);

    $response = $this->getJson('/v1.1/Sensors');

    $response->assertOk();

    $value = sta($response)->value();
    expect(sta($response)->iotCount())->toBe(2);
    expect($value)->toHaveCount(2);
    expect($value[0])->toHaveKey('@iot.id');
    expect($value[0])->toHaveKey('@iot.selfLink');
    expect($value[0]['name'])->toBe('TempSensor');
    expect($value[0]['encodingType'])->toBe('application/pdf');
    expect($value[0]['metadata'])->toBe('https://example.org/sensors/temp.pdf');
    expect($value[0]['@iot.selfLink'])->toEndWith('/Sensors('.$value[0]['@iot.id'].')');
    expect($value[0])->toHaveKey('Datastreams@iot.navigationLink');
    expect($value[0]['Datastreams@iot.navigationLink'])->toContain('/Sensors('.$value[0]['@iot.id'].')/Datastreams');
})->group('integration');

it('emits @iot.nextLink when more pages exist', function (): void {
    for ($i = 0; $i < 5; $i++) {
        SensorFactory::create([
            'name' => "Sensor-$i",
            'description' => "Desc-$i",
            'encoding_type' => 'application/pdf',
            'metadata' => "https://example.org/s/$i.pdf",
        ]);
    }

    $response = $this->getJson('/v1.1/Sensors?$top=2&$skip=0');

    $response->assertOk();
    $body = sta($response)->body();

    expect(sta($response)->iotCount())->toBe(5);
    expect(sta($response)->value())->toHaveCount(2);
    expect($body)->toHaveKey('@iot.nextLink');
    expect(sta($response)->iotNextLink())->toContain('$skip=2');
    expect(sta($response)->iotNextLink())->toContain('$top=2');
})->group('integration');

it('does not emit @iot.nextLink on the last page', function (): void {
    SensorFactory::create([
        'name' => 'Solo',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'm',
    ]);

    $response = $this->getJson('/v1.1/Sensors?$top=10&$skip=0');

    $response->assertOk();
    $body = sta($response)->body();
    expect(sta($response)->iotCount())->toBe(1);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('rejects a non-numeric $top with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Sensors?$top=abc');

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$top');
})->group('integration');

it('round-trips the create-sensors migration on pgsql_sta', function (): void {
    $exit = (int) $this->artisan('migrate:rollback', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    $exit = (int) $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'sensors'",
    );
    $names = array_map(static fn (object $row): string => (string) $row->column_name, $columns);
    sort($names);
    expect($names)->toBe([
        'created_at',
        'description',
        'encoding_type',
        'id',
        'metadata',
        'name',
        'properties',
        'updated_at',
    ]);
})->group('integration');
