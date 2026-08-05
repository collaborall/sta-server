<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;
use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\HistoricalLocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * STA-022: assert each factory returns its concrete entity type with an
 * integer primary key, replacing the `Model::query()->create()->getKey()`
 * mixed-typed call chain across the suite. Each factory pokes the real
 * Postgres via the dedicated `pgsql_sta` connection - asserting the wire
 * shape (typed return, integer id) without re-testing the entity's own
 * persistence behaviour, which is covered by the feature tests.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE observations, features_of_interest, datastreams, historical_location_locations, historical_locations, thing_locations, locations, things, sensors, observed_properties RESTART IDENTITY CASCADE'
    );
});

it('ThingFactory returns a typed Thing with an integer id', function (): void {
    $thing = ThingFactory::create(['name' => 'Probe']);

    expect($thing)->toBeInstanceOf(Thing::class);
    expect($thing->id)->toBeInt()->toBeGreaterThan(0);
    expect($thing->name)->toBe('Probe');
});

it('LocationFactory returns a typed Location with an integer id', function (): void {
    $location = LocationFactory::create(['name' => 'Pad-X']);

    expect($location)->toBeInstanceOf(Location::class);
    expect($location->id)->toBeInt()->toBeGreaterThan(0);
    expect($location->name)->toBe('Pad-X');
});

it('HistoricalLocationFactory returns a typed HistoricalLocation with an integer id', function (): void {
    $thing = ThingFactory::create();
    $hl = HistoricalLocationFactory::create(['thing_id' => $thing->id]);

    expect($hl)->toBeInstanceOf(HistoricalLocation::class);
    expect($hl->id)->toBeInt()->toBeGreaterThan(0);
    expect($hl->thing_id)->toBe($thing->id);
});

it('SensorFactory returns a typed Sensor with an integer id', function (): void {
    $sensor = SensorFactory::create(['name' => 'S-1']);

    expect($sensor)->toBeInstanceOf(Sensor::class);
    expect($sensor->id)->toBeInt()->toBeGreaterThan(0);
    expect($sensor->name)->toBe('S-1');
});

it('ObservedPropertyFactory returns a typed ObservedProperty with an integer id', function (): void {
    $op = ObservedPropertyFactory::create(['name' => 'Temp']);

    expect($op)->toBeInstanceOf(ObservedProperty::class);
    expect($op->id)->toBeInt()->toBeGreaterThan(0);
    expect($op->name)->toBe('Temp');
});

it('DatastreamFactory returns a typed Datastream with an integer id', function (): void {
    $thing = ThingFactory::create();
    $sensor = SensorFactory::create();
    $op = ObservedPropertyFactory::create();

    $datastream = DatastreamFactory::create([
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $op->id,
    ]);

    expect($datastream)->toBeInstanceOf(Datastream::class);
    expect($datastream->id)->toBeInt()->toBeGreaterThan(0);
    expect($datastream->thing_id)->toBe($thing->id);
});

it('FeatureOfInterestFactory returns a typed FeatureOfInterest with an integer id', function (): void {
    $foi = FeatureOfInterestFactory::create(['name' => 'FoI-1']);

    expect($foi)->toBeInstanceOf(FeatureOfInterest::class);
    expect($foi->id)->toBeInt()->toBeGreaterThan(0);
    expect($foi->name)->toBe('FoI-1');
});

it('ObservationFactory returns a typed Observation with an integer id', function (): void {
    $thing = ThingFactory::create();
    $sensor = SensorFactory::create();
    $op = ObservedPropertyFactory::create();
    $datastream = DatastreamFactory::create([
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $op->id,
    ]);
    $foi = FeatureOfInterestFactory::create();

    $observation = ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'result' => 42,
    ]);

    expect($observation)->toBeInstanceOf(Observation::class);
    expect($observation->id)->toBeInt()->toBeGreaterThan(0);
    expect($observation->datastream_id)->toBe($datastream->id);
});
