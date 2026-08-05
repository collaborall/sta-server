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

it('returns the OGC collection envelope with zero observed properties', function (): void {
    $response = $this->getJson('/v1.1/ObservedProperties');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    expect($body)->toHaveKey('value');
    expect(sta($response)->value())->toBeArray()->toBeEmpty();
    expect(sta($response)->iotCount())->toBe(0);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('lists existing observed properties with @iot.id, @iot.selfLink and navigation link', function (): void {
    ObservedPropertyFactory::create([
        'name' => 'AirTemperature',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'Ambient air temperature',
        'properties' => ['vocabulary' => 'QUDT'],
    ]);
    ObservedPropertyFactory::create([
        'name' => 'RelativeHumidity',
        'definition' => 'http://qudt.org/vocab/quantitykind/RelativeHumidity',
        'description' => 'Relative humidity',
        'properties' => null,
    ]);

    $response = $this->getJson('/v1.1/ObservedProperties');

    $response->assertOk();

    $value = sta($response)->value();
    expect(sta($response)->iotCount())->toBe(2);
    expect($value)->toHaveCount(2);
    expect($value[0])->toHaveKey('@iot.id');
    expect($value[0])->toHaveKey('@iot.selfLink');
    expect($value[0]['name'])->toBe('AirTemperature');
    expect($value[0]['definition'])->toBe('http://qudt.org/vocab/quantitykind/AirTemperature');
    expect($value[0]['@iot.selfLink'])->toEndWith('/ObservedProperties('.$value[0]['@iot.id'].')');
    expect($value[0])->toHaveKey('Datastreams@iot.navigationLink');
    expect($value[0]['Datastreams@iot.navigationLink'])->toContain('/ObservedProperties('.$value[0]['@iot.id'].')/Datastreams');
})->group('integration');

it('emits @iot.nextLink when more pages exist', function (): void {
    for ($i = 0; $i < 5; $i++) {
        ObservedPropertyFactory::create([
            'name' => "Prop-$i",
            'definition' => "https://example.org/vocab/p$i",
            'description' => "Desc-$i",
        ]);
    }

    $response = $this->getJson('/v1.1/ObservedProperties?$top=2&$skip=0');

    $response->assertOk();
    $body = sta($response)->body();

    expect(sta($response)->iotCount())->toBe(5);
    expect(sta($response)->value())->toHaveCount(2);
    expect($body)->toHaveKey('@iot.nextLink');
    expect(sta($response)->iotNextLink())->toContain('$skip=2');
    expect(sta($response)->iotNextLink())->toContain('$top=2');
})->group('integration');

it('does not emit @iot.nextLink on the last page', function (): void {
    ObservedPropertyFactory::create([
        'name' => 'Solo',
        'definition' => 'https://example.org/vocab/solo',
        'description' => 'd',
    ]);

    $response = $this->getJson('/v1.1/ObservedProperties?$top=10&$skip=0');

    $response->assertOk();
    $body = sta($response)->body();
    expect(sta($response)->iotCount())->toBe(1);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('rejects a non-numeric $top with STA-400', function (): void {
    $response = $this->getJson('/v1.1/ObservedProperties?$top=abc');

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$top');
})->group('integration');

it('round-trips the create-observed_properties migration on pgsql_sta', function (): void {
    $exit = (int) $this->artisan('migrate:rollback', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    $exit = (int) $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'observed_properties'",
    );
    $names = array_map(static fn (object $row): string => (string) $row->column_name, $columns);
    sort($names);
    expect($names)->toBe([
        'created_at',
        'definition',
        'description',
        'id',
        'name',
        'properties',
        'updated_at',
    ]);
})->group('integration');
