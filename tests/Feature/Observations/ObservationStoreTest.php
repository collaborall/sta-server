<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\ObservationStore;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE observations, features_of_interest, datastreams, historical_location_locations, historical_locations, thing_locations, locations, things, sensors, observed_properties RESTART IDENTITY CASCADE'
    );
});

it('bulkInsert inserts rows into the hypertable and returns the count', function (): void {
    $thing = ThingFactory::create(['name' => 'T']);
    $sensor = SensorFactory::create(['name' => 'S', 'description' => 'd', 'encoding_type' => 'application/pdf', 'metadata' => 'm']);
    $op = ObservedPropertyFactory::create(['name' => 'OP', 'definition' => 'https://example.org/op', 'description' => 'd']);
    $datastream = DatastreamFactory::create([
        'name' => 'DS', 'description' => 'd',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id, 'sensor_id' => $sensor->id, 'observed_property_id' => $op->id,
    ]);
    $foi = FeatureOfInterestFactory::create([
        'name' => 'F', 'description' => 'd', 'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    /** @var ConnectionResolverInterface $resolver */
    $resolver = app('db');
    $store = new ObservationStore($resolver);

    $count = $store->bulkInsert([
        [
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => $foi->id,
            'phenomenon_time' => new DateTimeImmutable('2026-05-19T10:00:00Z'),
            'result' => 21.5,
        ],
        [
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => $foi->id,
            'phenomenon_time' => '2026-05-19T11:00:00Z',
            'result_time' => new DateTimeImmutable('2026-05-19T11:00:01Z'),
            'result' => ['nested' => true],
            'result_quality' => ['confidence' => 'high'],
            'parameters' => ['source' => 'sim'],
        ],
    ]);

    expect($count)->toBe(2);
    expect((int) DB::connection('pgsql_sta')->table('observations')->count())->toBe(2);
})->group('integration');

it('bulkInsert returns 0 on empty input', function (): void {
    /** @var ConnectionResolverInterface $resolver */
    $resolver = app('db');
    $store = new ObservationStore($resolver);

    expect($store->bulkInsert([]))->toBe(0);
})->group('integration');

it('byDatastreamInWindow returns rows within the window', function (): void {
    $thing = ThingFactory::create(['name' => 'T']);
    $sensor = SensorFactory::create(['name' => 'S', 'description' => 'd', 'encoding_type' => 'application/pdf', 'metadata' => 'm']);
    $op = ObservedPropertyFactory::create(['name' => 'OP', 'definition' => 'https://example.org/op', 'description' => 'd']);
    $datastream = DatastreamFactory::create([
        'name' => 'DS', 'description' => 'd',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id, 'sensor_id' => $sensor->id, 'observed_property_id' => $op->id,
    ]);
    $foi = FeatureOfInterestFactory::create([
        'name' => 'F', 'description' => 'd', 'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);

    /** @var ConnectionResolverInterface $resolver */
    $resolver = app('db');
    $store = new ObservationStore($resolver);

    $store->bulkInsert([
        [
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => $foi->id,
            'phenomenon_time' => new DateTimeImmutable('2026-05-19T10:00:00Z'),
            'result' => 1.0,
        ],
        [
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => $foi->id,
            'phenomenon_time' => new DateTimeImmutable('2026-05-19T14:00:00Z'),
            'result' => 2.0,
        ],
    ]);

    $rows = $store->byDatastreamInWindow(
        (int) $datastream->id,
        new DateTimeImmutable('2026-05-19T09:00:00Z'),
        new DateTimeImmutable('2026-05-19T12:00:00Z'),
    );

    expect($rows->count())->toBe(1);
})->group('integration');
