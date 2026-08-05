<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Tests\Factories\HistoricalLocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE historical_location_locations, historical_locations, thing_locations, locations, things RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('returns the OGC collection envelope with zero historical locations', function (): void {
    $response = $this->getJson('/v1.1/HistoricalLocations');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    expect($body)->toHaveKey('value');
    expect(sta($response)->value())->toBeArray()->toBeEmpty();
    expect(sta($response)->iotCount())->toBe(0);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('lists existing historical locations with @iot.id, @iot.selfLink and navigation links', function (): void {
    $thing = ThingFactory::create(['name' => 'Vessel-X']);
    HistoricalLocationFactory::create([
        'thing_id' => $thing->id,
        'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z'),
    ]);

    $response = $this->getJson('/v1.1/HistoricalLocations');

    $response->assertOk();

    $value = sta($response)->value();
    expect(sta($response)->iotCount())->toBe(1);
    expect($value)->toHaveCount(1);
    expect($value[0])->toHaveKey('@iot.id');
    expect($value[0])->toHaveKey('@iot.selfLink');
    expect($value[0])->toHaveKey('time');
    expect($value[0]['@iot.selfLink'])
        ->toEndWith('/HistoricalLocations('.$value[0]['@iot.id'].')');
    expect($value[0])->toHaveKey('Thing@iot.navigationLink');
    expect($value[0])->toHaveKey('Locations@iot.navigationLink');
})->group('integration');

it('emits @iot.nextLink when more pages exist', function (): void {
    $thing = ThingFactory::create(['name' => 'Multi']);
    for ($i = 0; $i < 5; $i++) {
        HistoricalLocationFactory::create([
            'thing_id' => $thing->id,
            'time' => CarbonImmutable::parse('2026-05-18T10:00:00Z')->addSeconds($i),
        ]);
    }

    $response = $this->getJson('/v1.1/HistoricalLocations?$top=2&$skip=0');

    $response->assertOk();
    $body = sta($response)->body();

    expect(sta($response)->iotCount())->toBe(5);
    expect(sta($response)->value())->toHaveCount(2);
    expect($body)->toHaveKey('@iot.nextLink');
    expect(sta($response)->iotNextLink())->toContain('$skip=2');
    expect(sta($response)->iotNextLink())->toContain('$top=2');
})->group('integration');

it('rejects a non-numeric $top with STA-400', function (): void {
    $response = $this->getJson('/v1.1/HistoricalLocations?$top=abc');

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$top');
})->group('integration');

it('round-trips the create-historical-locations migrations on pgsql_sta', function (): void {
    $exit = (int) $this->artisan('migrate:rollback', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    $exit = (int) $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    expect($exit)->toBe(0);

    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'historical_locations'",
    );
    $names = array_map(static fn (object $row): string => (string) $row->column_name, $columns);
    sort($names);
    expect($names)->toBe([
        'created_at',
        'id',
        'thing_id',
        'time',
        'updated_at',
    ]);
})->group('integration');
