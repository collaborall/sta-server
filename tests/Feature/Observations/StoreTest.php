<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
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
 * @return array{0: Datastream, 1: FeatureOfInterest, 2: Thing, 3: Location}
 */
function makeStoreObservationFixture(): array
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

    // Attach a Location to the Thing so FoI auto-resolution works on
    // tests that omit FeatureOfInterest. Use a deterministic created_at.
    $location = LocationFactory::create([
        'name' => 'L',
        'description' => 'd',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [5.0, 53.0]],
    ]);
    $thing->locations()->attach($location->id);

    return [$datastream, $foi, $thing, $location];
}

function validStoreObservationPayload(int $datastreamId, int $foiId): array
{
    return [
        'phenomenonTime' => '2026-05-19T12:00:00Z',
        'resultTime' => '2026-05-19T12:00:01Z',
        'result' => 21.5,
        'resultQuality' => ['confidence' => 'high'],
        'parameters' => ['source' => 'sim'],
        'Datastream' => ['@iot.id' => $datastreamId],
        'FeatureOfInterest' => ['@iot.id' => $foiId],
    ];
}

it('creates an Observation and returns 201 with Location header', function (): void {
    [$datastream, $foi] = makeStoreObservationFixture();

    $response = $this->postJson('/v1.1/Observations', validStoreObservationPayload(
        (int) $datastream->id,
        (int) $foi->id,
    ));

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['result'])->toBe(21.5);
    expect($body['phenomenonTime'])->toContain('2026-05-19T12:00:00');
    expect($body['resultQuality'])->toBe(['confidence' => 'high']);
    expect($body['parameters'])->toBe(['source' => 'sim']);
    expect($body)->toHaveKey('@iot.id');
    expect($body)->toHaveKey('@iot.selfLink');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/Observations('.$id.')');

    expect(Observation::query()->find($id))->not->toBeNull();
})->group('integration');

it('returns STA-422 when phenomenonTime is missing', function (): void {
    [$datastream, $foi] = makeStoreObservationFixture();
    $payload = validStoreObservationPayload((int) $datastream->id, (int) $foi->id);
    unset($payload['phenomenonTime']);

    $response = $this->postJson('/v1.1/Observations', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('phenomenonTime');
})->group('integration');

it('returns STA-422 when phenomenonTime is malformed', function (): void {
    [$datastream, $foi] = makeStoreObservationFixture();
    $payload = validStoreObservationPayload((int) $datastream->id, (int) $foi->id);
    $payload['phenomenonTime'] = 'not-a-date';

    $response = $this->postJson('/v1.1/Observations', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('phenomenonTime');
})->group('integration');

it('accepts an ISO 8601 interval for phenomenonTime', function (): void {
    [$datastream, $foi] = makeStoreObservationFixture();
    $payload = validStoreObservationPayload((int) $datastream->id, (int) $foi->id);
    $payload['phenomenonTime'] = '2026-05-19T12:00:00Z/2026-05-19T13:00:00Z';

    $response = $this->postJson('/v1.1/Observations', $payload);

    $response->assertStatus(201);
})->group('integration');

it('returns STA-422 when result is missing', function (): void {
    [$datastream, $foi] = makeStoreObservationFixture();
    $payload = validStoreObservationPayload((int) $datastream->id, (int) $foi->id);
    unset($payload['result']);

    $response = $this->postJson('/v1.1/Observations', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('result');
})->group('integration');

it('returns STA-422 when Datastream is missing', function (): void {
    [$datastream, $foi] = makeStoreObservationFixture();
    $payload = validStoreObservationPayload((int) $datastream->id, (int) $foi->id);
    unset($payload['Datastream']);

    $response = $this->postJson('/v1.1/Observations', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('Datastream');
})->group('integration');

it('returns STA-422 when Datastream reference does not exist', function (): void {
    [, $foi] = makeStoreObservationFixture();
    $payload = validStoreObservationPayload(999_999, (int) $foi->id);

    $response = $this->postJson('/v1.1/Observations', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('Datastream');
})->group('integration');

it('returns STA-422 when FeatureOfInterest reference does not exist', function (): void {
    [$datastream] = makeStoreObservationFixture();
    $payload = validStoreObservationPayload((int) $datastream->id, 999_999);

    $response = $this->postJson('/v1.1/Observations', $payload);

    $response->assertStatus(422);
    expect(sta($response)->errorTarget())->toBe('FeatureOfInterest');
})->group('integration');

it('accepts a complex Map result per OMS', function (): void {
    [$datastream, $foi] = makeStoreObservationFixture();
    $payload = validStoreObservationPayload((int) $datastream->id, (int) $foi->id);
    $payload['result'] = ['mean' => 1.5, 'stddev' => 0.2, 'samples' => 100];

    $response = $this->postJson('/v1.1/Observations', $payload);

    $response->assertStatus(201);
    expect(sta($response)->body()['result'])->toBe(['mean' => 1.5, 'stddev' => 0.2, 'samples' => 100]);
})->group('integration');
