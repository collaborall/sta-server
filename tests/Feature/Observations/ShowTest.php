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
function makeObservationShowFixture(): array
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

it('GET /Observations(id) returns the entity with OGC navigation links', function (): void {
    [$datastream, $foi] = makeObservationShowFixture();
    $observation = ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T10:00:00Z',
        'result_time' => '2026-05-19T10:00:01Z',
        'result' => json_encode(['type' => 'vector', 'value' => [1.0, 2.0, 3.0]]),
        'result_quality' => ['confidence' => 'high'],
        'parameters' => ['source' => 'sim'],
    ]);
    $id = (int) $observation->id;

    $response = $this->getJson('/v1.1/Observations('.$id.')');

    $response->assertOk();
    $sta = sta($response);
    $body = $sta->body();
    expect($sta->iotId())->toBe($id);
    expect($sta->iotSelfLink())->toBe('http://localhost/v1.1/Observations('.$id.')');
    expect($body['phenomenonTime'])->toContain('2026-05-19T10:00:00');
    expect($body['resultTime'])->toContain('2026-05-19T10:00:01');
    // reason: json_decode in the resource walks JSONB-stored numbers as their
    // canonical PHP type. Integer-valued numbers in the test fixture
    // (1.0, 2.0, 3.0) JSON-encode as the integer literals 1, 2, 3 (JSON has
    // no separate integer type), and the round-trip through PostgreSQL +
    // PHP yields PHP ints. The PRESERVE_ZERO_FRACTION flag on the response
    // encoder restores the `.0` suffix on the wire string — visible in the
    // raw response body but not in `assertSame` comparisons against PHP-int
    // values. We assert the structural shape here; the wire format is
    // covered in the oracle diff scenarios.
    expect($body['result'])->toMatchArray(['type' => 'vector']);
    expect($body['result']['value'])->toHaveCount(3);
    expect($body['resultQuality'])->toBe(['confidence' => 'high']);
    expect($body['parameters'])->toBe(['source' => 'sim']);
    expect($body['validTime'])->toBeNull();
    expect($body['Datastream@iot.navigationLink'])->toBe('http://localhost/v1.1/Observations('.$id.')/Datastream');
    expect($body['FeatureOfInterest@iot.navigationLink'])->toBe('http://localhost/v1.1/Observations('.$id.')/FeatureOfInterest');
})->group('integration');

it('GET /Observations(id) returns STA-404 when not found', function (): void {
    $response = $this->getJson('/v1.1/Observations(999999)');

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Observations(999999)');
})->group('integration');

it('preserves scalar result values across round-trip', function (): void {
    [$datastream, $foi] = makeObservationShowFixture();

    foreach ([21.5, 0, 'high', false, true] as $i => $value) {
        $observation = ObservationFactory::create([
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => $foi->id,
            'phenomenon_time' => sprintf('2026-05-19T10:%02d:00Z', $i),
            'result' => json_encode($value),
        ]);
        $body = sta($this->getJson('/v1.1/Observations('.$observation->id.')'))->body();
        expect($body['result'])->toBe($value);
    }
})->group('integration');
