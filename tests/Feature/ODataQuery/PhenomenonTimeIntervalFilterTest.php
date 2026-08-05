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

/*
 * Discussion #10 (2026-07-15, justinschembri): a `$filter` on phenomenonTime
 * using an ISO 8601 interval literal (`<start>/<end>`) returned STA-400
 * ("unexpected token '/'"). We persist an interval's start instant
 * (ADR-0011), so the filter now parses and matches on that start.
 */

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

function seedObservationAt(string $phenomenonTime): void
{
    $thing = ThingFactory::create(['name' => 'T']);
    $sensor = SensorFactory::create(['name' => 'S', 'description' => 'd', 'encoding_type' => 'application/pdf', 'metadata' => 'm']);
    $op = ObservedPropertyFactory::create(['name' => 'OP', 'definition' => 'https://example.org/op', 'description' => 'd']);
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
        'name' => 'FoI',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'feature' => ['type' => 'Point', 'coordinates' => [5.0, 53.0]],
    ]);

    ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => $phenomenonTime,
        'result' => 1,
    ]);
}

it('accepts an interval-literal phenomenonTime filter and matches on the start instant', function (): void {
    seedObservationAt('2026-07-15T07:44:16Z');

    // Interval whose start is the observation's phenomenonTime -> 1 match.
    $hit = $this->getJson('/v1.1/Observations?'.http_build_query([
        '$filter' => 'phenomenonTime eq 2026-07-15T07:44:16Z/2026-07-15T07:49:16Z',
    ]));
    $hit->assertOk();
    expect(sta($hit)->iotCount())->toBe(1);

    // Interval whose start differs -> no match (but still a clean 200).
    $miss = $this->getJson('/v1.1/Observations?'.http_build_query([
        '$filter' => 'phenomenonTime eq 2026-07-15T09:00:00Z/2026-07-15T09:05:00Z',
    ]));
    $miss->assertOk();
    expect(sta($miss)->iotCount())->toBe(0);
})->group('integration');

it('accepts fractional seconds and offsets in the interval end (the reported shape)', function (): void {
    seedObservationAt('2026-07-15T07:44:16Z');

    $response = $this->getJson('/v1.1/Observations?'.http_build_query([
        '$filter' => 'phenomenonTime eq 2026-07-15T07:44:16+00:00/2026-07-15T07:49:16.005000+00:00',
    ]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
})->group('integration');
