<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Entities\Thing;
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
    // reason: STA-008 adds `observations` to the FK graph — the TRUNCATE
    // chain must include it whenever its parents (datastreams,
    // features_of_interest) are reset.
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE observations, features_of_interest, datastreams, historical_location_locations, historical_locations, thing_locations, locations, things, sensors, observed_properties RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/**
 * @return array{0: Datastream, 1: FeatureOfInterest, 2: Thing}
 */
function makeObservationFixture(): array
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

    return [$datastream, $foi, $thing];
}

it('GET /Observations returns an empty collection with @iot.count=0', function (): void {
    $response = $this->getJson('/v1.1/Observations');

    $response->assertOk();
    $sta = sta($response);
    $body = $sta->body();
    expect($sta->iotCount())->toBe(0);
    expect($sta->value())->toBe([]);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('GET /Observations lists Observations with @iot.count and value', function (): void {
    [$datastream, $foi] = makeObservationFixture();

    ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T12:00:00Z',
        'result' => json_encode(21.5),
    ]);

    $response = $this->getJson('/v1.1/Observations');

    $response->assertOk();
    $value = sta($response)->value();
    expect(sta($response)->iotCount())->toBe(1);
    expect($value)->toHaveCount(1);
    expect($value[0]['result'])->toBe(21.5);
    expect($value[0])->toHaveKey('Datastream@iot.navigationLink');
    expect($value[0])->toHaveKey('FeatureOfInterest@iot.navigationLink');
})->group('integration');

it('omits @iot.count when $count=false but still paginates via LIMIT probe', function (): void {
    [$datastream, $foi] = makeObservationFixture();

    foreach (range(0, 4) as $i) {
        ObservationFactory::create([
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => $foi->id,
            'phenomenon_time' => sprintf('2026-05-19T12:0%d:00Z', $i),
            'result' => json_encode($i),
        ]);
    }

    $response = $this->getJson('/v1.1/Observations?$top=2&$skip=0&$count=false');

    $response->assertOk();
    $sta = sta($response);
    $body = $sta->body();
    // $count=false → OGC § 9.3.2.9 default: no @iot.count, no COUNT(*).
    expect($body)->not->toHaveKey('@iot.count');
    expect($sta->value())->toHaveCount(2);
    // nextLink still present, derived from the LIMIT $top+1 probe.
    expect($body)->toHaveKey('@iot.nextLink');
})->group('integration');

it('emits @iot.count when $count=true', function (): void {
    [$datastream, $foi] = makeObservationFixture();

    ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T12:00:00Z',
        'result' => json_encode(1),
    ]);

    $response = $this->getJson('/v1.1/Observations?$count=true');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
})->group('integration');

it('rejects an invalid $count value with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Observations?$count=yes');

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$count');
})->group('integration');

it('GET /Observations paginates via $top + $skip with @iot.nextLink', function (): void {
    [$datastream, $foi] = makeObservationFixture();

    foreach (range(0, 4) as $i) {
        ObservationFactory::create([
            'datastream_id' => $datastream->id,
            'feature_of_interest_id' => $foi->id,
            'phenomenon_time' => sprintf('2026-05-19T12:0%d:00Z', $i),
            'result' => json_encode($i),
        ]);
    }

    $response = $this->getJson('/v1.1/Observations?$top=2&$skip=0');

    $response->assertOk();
    $sta = sta($response);
    $body = $sta->body();
    expect($sta->iotCount())->toBe(5);
    expect($sta->value())->toHaveCount(2);
    expect($body)->toHaveKey('@iot.nextLink');
    expect($sta->iotNextLink())->toContain('$top=2');
    expect($sta->iotNextLink())->toContain('$skip=2');
})->group('integration');
