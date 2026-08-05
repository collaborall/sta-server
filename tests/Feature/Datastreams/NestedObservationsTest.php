<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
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

/**
 * @return array{0: Datastream, 1: FeatureOfInterest}
 */
function makeNestedDsObservationsFixture(): array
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

    return [$datastream, $foi];
}

it('GET /Datastreams(id)/Observations returns the Observations linked to the parent', function (): void {
    [$datastream, $foi] = makeNestedDsObservationsFixture();

    foreach (range(0, 2) as $i) {
        ObservationFactory::create([
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => $foi->id,
            'phenomenon_time' => sprintf('2026-05-19T10:%02d:00Z', $i),
            'result' => json_encode($i),
        ]);
    }

    $response = $this->getJson('/v1.1/Datastreams('.$datastream->id.')/Observations');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(3);
    expect(sta($response)->value())->toHaveCount(3);
})->group('integration');

it('GET /Datastreams(id)/Observations on missing parent returns STA-404', function (): void {
    $response = $this->getJson('/v1.1/Datastreams(999999)/Observations');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('GET /Datastreams(id)/Observations paginates with @iot.nextLink', function (): void {
    [$datastream, $foi] = makeNestedDsObservationsFixture();

    foreach (range(0, 3) as $i) {
        ObservationFactory::create([
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => $foi->id,
            'phenomenon_time' => sprintf('2026-05-19T10:%02d:00Z', $i),
            'result' => json_encode($i),
        ]);
    }

    $response = $this->getJson('/v1.1/Datastreams('.$datastream->id.')/Observations?$top=2&$skip=0');

    $response->assertOk();
    $sta = sta($response);
    $body = $sta->body();
    expect($sta->iotCount())->toBe(4);
    expect($sta->value())->toHaveCount(2);
    expect($body)->toHaveKey('@iot.nextLink');
})->group('integration');
