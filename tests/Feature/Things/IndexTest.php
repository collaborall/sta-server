<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('returns the OGC collection envelope with zero things', function (): void {
    $response = $this->getJson('/v1.1/Things');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    expect($body)->toHaveKey('value');
    expect(sta($response)->value())->toBeArray()->toBeEmpty();
    expect(sta($response)->iotCount())->toBe(0);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('lists existing things with @iot.id and @iot.selfLink', function (): void {
    ThingFactory::create([
        'name' => 'Pump-A',
        'description' => 'Bilge pump on vessel A',
        'properties' => ['serial' => 'A-001'],
    ]);
    ThingFactory::create([
        'name' => 'Pump-B',
        'description' => null,
        'properties' => null,
    ]);

    $response = $this->getJson('/v1.1/Things');

    $response->assertOk();

    $value = sta($response)->value();
    expect(sta($response)->iotCount())->toBe(2);
    expect($value)->toHaveCount(2);
    expect($value[0])->toHaveKey('@iot.id');
    expect($value[0])->toHaveKey('@iot.selfLink');
    expect($value[0]['name'])->toBe('Pump-A');
    expect($value[0]['@iot.selfLink'])->toEndWith('/Things('.$value[0]['@iot.id'].')');
    expect($value[0])->toHaveKey('Datastreams@iot.navigationLink');
    expect($value[0])->toHaveKey('HistoricalLocations@iot.navigationLink');
    expect($value[0])->toHaveKey('Locations@iot.navigationLink');
})->group('integration');

it('emits @iot.nextLink when more pages exist', function (): void {
    for ($i = 0; $i < 5; $i++) {
        ThingFactory::create(['name' => "Thing-$i"]);
    }

    $response = $this->getJson('/v1.1/Things?$top=2&$skip=0');

    $response->assertOk();
    $body = sta($response)->body();

    expect(sta($response)->iotCount())->toBe(5);
    expect(sta($response)->value())->toHaveCount(2);
    expect($body)->toHaveKey('@iot.nextLink');
    expect(sta($response)->iotNextLink())->toContain('$skip=2');
    expect(sta($response)->iotNextLink())->toContain('$top=2');
})->group('integration');

it('omits @iot.nextLink on the last page', function (): void {
    ThingFactory::create(['name' => 'only-one']);

    $response = $this->getJson('/v1.1/Things?$top=10');
    $body = sta($response)->body();

    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('rejects a non-numeric $top with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Things?$top=abc');

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$top');
})->group('integration');

/*
 * Closes the dormant array-input branch of ThingController::positiveInt.
 * Laravel parses `?$top[]=1` as an array; the helper must reject it with
 * STA-400 rather than coercing or 500ing. Locking the behaviour here
 * keeps the branch from drifting to zero coverage as additional entities
 * reuse the helper.
 */
it('rejects an array-shaped $top with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$top' => ['1']]));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$top');
})->group('integration');

it('rejects an array-shaped $skip with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$skip' => ['0']]));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$skip');
})->group('integration');

it('round-trips the create-things migration on pgsql_sta', function (): void {
    $exit = (int) $this->artisan('migrate:rollback', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    $exit = (int) $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'things'",
    );
    $names = array_map(static fn (object $row): string => (string) $row->column_name, $columns);
    sort($names);
    expect($names)->toBe(['controlling_connector_id', 'created_at', 'description', 'id', 'name', 'properties', 'type', 'updated_at']);
})->group('integration');

it('caps $top at the configured maximum', function (): void {
    config()->set('sensorthings.pagination.max_top', 3);
    for ($i = 0; $i < 10; $i++) {
        ThingFactory::create(['name' => "T-$i"]);
    }

    $response = $this->getJson('/v1.1/Things?$top=999');

    $response->assertOk();
    expect(sta($response)->value())->toHaveCount(3);
})->group('integration');
