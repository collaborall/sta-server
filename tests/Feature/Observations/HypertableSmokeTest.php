<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE observations, features_of_interest, datastreams, historical_location_locations, historical_locations, thing_locations, locations, things, sensors, observed_properties RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('registers the observations hypertable in timescaledb_information', function (): void {
    /** @var array<int, object{hypertable_name: string}> $rows */
    $rows = DB::connection('pgsql_sta')->select(
        "SELECT hypertable_name FROM timescaledb_information.hypertables WHERE hypertable_name = 'observations'"
    );

    expect($rows)->not->toBeEmpty();
    expect($rows[0]->hypertable_name)->toBe('observations');
})->group('integration');

it('creates a chunk when an Observation row is inserted', function (): void {
    $thing = ThingFactory::create(['name' => 'T']);
    $sensor = SensorFactory::create([
        'name' => 'S',
        'description' => 'd',
        'encoding_type' => 'application/pdf',
        'metadata' => 'm',
    ]);
    $op = ObservedPropertyFactory::create([
        'name' => 'OP',
        'definition' => 'https://example.org/op',
        'description' => 'd',
    ]);
    $datastream = DatastreamFactory::create([
        'name' => 'DS',
        'description' => 'd',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $op->id,
    ]);
    $foi = FeatureOfInterestFactory::create([
        'name' => 'F',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T10:00:00Z',
        'result' => json_encode(1.0),
    ]);

    /** @var array<int, object{count: int}> $count */
    $count = DB::connection('pgsql_sta')->select(
        "SELECT COUNT(*)::int AS count FROM timescaledb_information.chunks WHERE hypertable_name = 'observations'"
    );

    expect((int) $count[0]->count)->toBeGreaterThanOrEqual(1);
})->group('integration');

it('exposes the composite (datastream_id, phenomenon_time DESC) index', function (): void {
    /** @var array<int, object{indexname: string}> $rows */
    $rows = DB::connection('pgsql_sta')->select(
        "SELECT indexname FROM pg_indexes WHERE tablename = 'observations' AND indexname = 'observations_datastream_phenomenon_time_idx'"
    );

    expect($rows)->not->toBeEmpty();
})->group('integration');
