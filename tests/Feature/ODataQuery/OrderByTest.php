<?php

declare(strict_types=1);
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/**
 * `$orderby` end-to-end. Things exercise the string column path; the
 * Observation suite at the bottom of this file exercises the datetime
 * column path (`phenomenonTime`) on the TimescaleDB hypertable. Spec
 * reference: OGC 15-078r6 § 9.4.5.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE observations, features_of_interest, datastreams, observed_properties, sensors, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('orders ascending by a string column', function (): void {
    ThingFactory::create(['name' => 'Charlie', 'description' => 'C']);
    ThingFactory::create(['name' => 'Alpha', 'description' => 'A']);
    ThingFactory::create(['name' => 'Bravo', 'description' => 'B']);

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$orderby' => 'name asc']));

    $response->assertOk();
    $names = array_column(sta($response)->value(), 'name');
    expect($names)->toBe(['Alpha', 'Bravo', 'Charlie']);
})->group('integration');

it('orders descending by id', function (): void {
    ThingFactory::create(['name' => 'A', 'description' => null]);
    ThingFactory::create(['name' => 'B', 'description' => null]);
    ThingFactory::create(['name' => 'C', 'description' => null]);

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$orderby' => 'id desc']));

    $response->assertOk();
    $ids = array_column(sta($response)->value(), '@iot.id');
    expect($ids)->toBe([3, 2, 1]);
})->group('integration');

it('defaults the direction to asc when omitted', function (): void {
    ThingFactory::create(['name' => 'Z', 'description' => null]);
    ThingFactory::create(['name' => 'A', 'description' => null]);

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$orderby' => 'name']));

    $response->assertOk();
    $names = array_column(sta($response)->value(), 'name');
    expect($names)->toBe(['A', 'Z']);
})->group('integration');

it('applies multiple sort keys in declaration order', function (): void {
    ThingFactory::create(['name' => 'Same', 'description' => 'second']);
    ThingFactory::create(['name' => 'Same', 'description' => 'first']);
    ThingFactory::create(['name' => 'Other', 'description' => 'zzz']);

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$orderby' => 'name asc, id desc']));

    $response->assertOk();
    $value = sta($response)->value();
    expect($value[0]['name'])->toBe('Other');
    // Two 'Same' rows — id desc means the higher id (1 created first... wait,
    // sequence starts at 1 so the FIRST insert is id=1). With name asc, the
    // two 'Same' rows are last; with id desc among them, id=2 comes before id=1.
    expect($value[1]['@iot.id'])->toBe(2);
    expect($value[2]['@iot.id'])->toBe(1);
})->group('integration');

it('returns STA-400 with target $orderby for an unknown property', function (): void {
    ThingFactory::create(['name' => 'X', 'description' => null]);

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$orderby' => 'foo asc']));

    $response->assertStatus(400);
    $sta = sta($response);
    expect($sta->errorCode())->toBe('STA-400');
    expect($sta->errorTarget())->toBe('$orderby');
    expect($sta->errorMessage())->toContain("'foo'");
})->group('integration');

it('returns STA-400 with target $orderby for an unknown direction', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$orderby' => 'name xyz']));

    $response->assertStatus(400);
    expect(sta($response)->errorTarget())->toBe('$orderby');
    expect(sta($response)->errorMessage())->toContain("'asc' or 'desc'");
})->group('integration');

it('returns STA-400 with target $orderby for a nested path', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$orderby' => 'Datastreams/name']));

    $response->assertStatus(400);
    expect(sta($response)->errorTarget())->toBe('$orderby');
    expect(sta($response)->errorMessage())->toContain('nested $orderby');
})->group('integration');

it('orders Observations by phenomenonTime desc on the hypertable', function (): void {
    // Seed two Things → Datastream → three Observations with distinct
    // phenomenon_time values so the descending sort is observable.
    $thing = ThingFactory::create(['name' => 'Thing A', 'description' => null]);
    $sensor = SensorFactory::create([
        'name' => 'S1',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'http://example.org/s1',
    ]);
    $observed = ObservedPropertyFactory::create([
        'name' => 'OP1',
        'definition' => 'http://example.org/op1',
        'description' => 'd',
    ]);
    $datastream = DatastreamFactory::create([
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $observed->id,
        'name' => 'DS1',
        'description' => 'd',
        'unit_of_measurement' => json_encode(['name' => 'C', 'symbol' => '°C', 'definition' => 'http://example.org/c']),
        'observation_type' => 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
    ]);

    // Use a single FoI to satisfy the Observations FK + composite PK shape.
    DB::connection('pgsql_sta')->table('features_of_interest')->insert([
        'id' => 1,
        'name' => 'FoI 1',
        'description' => 'd',
        'encoding_type' => 'application/vnd.geo+json',
        'feature' => DB::connection('pgsql_sta')->raw("ST_GeomFromGeoJSON('".json_encode(['type' => 'Point', 'coordinates' => [4.0, 52.0]])."')"),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach (['2026-01-01T00:00:00Z', '2026-03-01T00:00:00Z', '2026-02-01T00:00:00Z'] as $t) {
        ObservationFactory::create([
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => 1,
            'phenomenon_time' => $t,
            'result' => json_encode(1.0),
        ]);
    }

    $response = $this->getJson('/v1.1/Observations?'.http_build_query(['$orderby' => 'phenomenonTime desc']));

    $response->assertOk();
    $times = array_column(sta($response)->value(), 'phenomenonTime');
    // Descending: March → February → January.
    expect($times[0])->toContain('2026-03-01');
    expect($times[1])->toContain('2026-02-01');
    expect($times[2])->toContain('2026-01-01');
})->group('integration');

it('combines $orderby with $top and threads both through @iot.nextLink', function (): void {
    ThingFactory::create(['name' => 'A', 'description' => null]);
    ThingFactory::create(['name' => 'B', 'description' => null]);
    ThingFactory::create(['name' => 'C', 'description' => null]);

    $response = $this->getJson('/v1.1/Things?'.http_build_query([
        '$orderby' => 'id desc',
        '$top' => 2,
    ]));

    $response->assertOk();
    expect(sta($response)->iotNextLink())->toContain('$orderby=id%20desc');
})->group('integration');
