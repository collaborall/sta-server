<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * Exercises the nested-create endpoint reported on Geonovum testbed
 * discussion #10:
 *   POST /v1.1/Datastreams({id})/Observations.
 *
 * OGC 15-078r6 § 9.2.6 — POSTing to a navigation-link collection creates the
 * related entity with the parent link set from the URL. Before the fix this
 * route only had a GET registration and returned STA-405 on POST.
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

function makeNestedObservationDatastream(): Datastream
{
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
    // Attach a Location so the FoI auto-resolves (OGC § 10.2.1).
    $location = LocationFactory::create([
        'name' => 'Loc',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [5.0, 53.0]],
    ]);
    $thing->locations()->attach($location->id);

    return DatastreamFactory::create([
        'name' => 'DS',
        'description' => 'd',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'u'],
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $op->id,
    ]);
}

it('creates an Observation bound to the Datastream from the URL', function (): void {
    $datastream = makeNestedObservationDatastream();

    $response = $this->postJson('/v1.1/Datastreams('.$datastream->id.')/Observations', [
        'phenomenonTime' => '2026-05-19T12:00:00Z',
        'result' => 10,
    ]);

    $response->assertStatus(201);
    $response->assertHeader('Location');
    expect($response->headers->get('Location'))->toContain('/v1.1/Observations(');
    expect(sta($response)->body()['result'])->toBe(10);

    $observation = Observation::query()->findOrFail(sta($response)->iotId());
    expect($observation->datastream_id)->toBe((int) $datastream->id);
    // FoI auto-resolved from the Thing's current Location.
    expect($observation->feature_of_interest_id)->not->toBeNull();
})->group('integration');

it('accepts a body Datastream link that matches the URL id', function (): void {
    $datastream = makeNestedObservationDatastream();

    $response = $this->postJson('/v1.1/Datastreams('.$datastream->id.')/Observations', [
        'phenomenonTime' => '2026-05-19T12:00:00Z',
        'result' => 10,
        'Datastream' => ['@iot.id' => $datastream->id],
    ]);

    $response->assertStatus(201);
    expect(Observation::query()->findOrFail(sta($response)->iotId())->datastream_id)
        ->toBe((int) $datastream->id);
})->group('integration');

it('rejects a body Datastream link that conflicts with the URL id', function (): void {
    $datastream = makeNestedObservationDatastream();
    $other = makeNestedObservationDatastream();

    $response = $this->postJson('/v1.1/Datastreams('.$datastream->id.')/Observations', [
        'phenomenonTime' => '2026-05-19T12:00:00Z',
        'result' => 10,
        'Datastream' => ['@iot.id' => $other->id],
    ]);

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('Datastream');
})->group('integration');

it('returns STA-404 when the parent Datastream does not exist', function (): void {
    $response = $this->postJson('/v1.1/Datastreams(999999)/Observations', [
        'phenomenonTime' => '2026-05-19T12:00:00Z',
        'result' => 10,
    ]);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('resolves the named store route with the parent id', function (): void {
    $url = route('sensorthings.Datastreams.Observations.store', ['id' => 7]);

    expect($url)->toEndWith('/v1.1/Datastreams(7)/Observations');
})->group('integration');
