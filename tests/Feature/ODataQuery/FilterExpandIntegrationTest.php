<?php

declare(strict_types=1);
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/**
 * Outer `$filter` with a multi-segment property reference (e.g.
 * `?$filter=Datastreams/name eq 'X'`) now resolves to a `whereHas`
 * existence check via the QueryBuilderVisitor's STA-010b extension. The
 * deferral message that STA-010a emitted is gone — clients can filter on
 * navigation columns now.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3 + § 9.4.3.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, observed_properties, sensors, historical_location_locations, historical_locations, thing_locations, locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');

    $sensor = SensorFactory::create([
        'name' => 'S', 'description' => 's',
        'encoding_type' => 'application/pdf', 'metadata' => 'http://x',
    ]);
    $op = ObservedPropertyFactory::create([
        'name' => 'O', 'definition' => 'http://example.org/o', 'description' => 'o',
    ]);

    $hot = ThingFactory::create(['name' => 'Hot', 'description' => null]);
    $cold = ThingFactory::create(['name' => 'Cold', 'description' => null]);

    DatastreamFactory::create([
        'name' => 'temperature', 'description' => 'd',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'http://x'],
        'observation_type' => 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
        'thing_id' => $hot->id, 'sensor_id' => $sensor->id, 'observed_property_id' => $op->id,
    ]);
    DatastreamFactory::create([
        'name' => 'humidity', 'description' => 'd',
        'unit_of_measurement' => ['name' => '%', 'symbol' => '%', 'definition' => 'http://x'],
        'observation_type' => 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
        'thing_id' => $cold->id, 'sensor_id' => $sensor->id, 'observed_property_id' => $op->id,
    ]);
});

it('resolves a multi-segment $filter against the related entity', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query([
        '$filter' => "Datastreams/name eq 'temperature'",
    ]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe('Hot');
})->group('integration');

it('composes outer $filter with $expand without crossing wires', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query([
        '$filter' => "Datastreams/name eq 'temperature'",
        '$expand' => 'Datastreams',
    ]));

    $response->assertOk();
    $value = sta($response)->value();
    expect(sta($response)->iotCount())->toBe(1);
    expect($value[0]['name'])->toBe('Hot');
    expect($value[0])->toHaveKey('Datastreams');
    // The expanded Datastreams collection on a matching Thing carries
    // the Thing's actual Datastreams — not just the ones that matched the
    // filter. OGC § 9.4.3 — `$filter` constrains the outer set;
    // `$expand` inlines the related entity wholesale on each survivor.
    expect($value[0]['Datastreams'])->toBeArray()->toHaveCount(1);
})->group('integration');

it('rejects a multi-segment $filter against an unknown navigation', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query([
        '$filter' => "WhereverThis/name eq 'X'",
    ]));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$filter');
})->group('integration');
