<?php

declare(strict_types=1);
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/**
 * `$expand` end-to-end across the supported entity surface. Things is the
 * primary witness — the trait is identical for the other entities and a
 * green sweep here implies the rest. Spec reference: OGC 15-078r6 § 9.4.3.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, observed_properties, sensors, historical_location_locations, historical_locations, thing_locations, locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
    config()->set('sensorthings.odata.expand_max_depth', 2);
    config()->set('sensorthings.odata.expand_default_top', 100);

    $thing = ThingFactory::create(['name' => 'Pump 1', 'description' => 'Bilge A']);
    ThingFactory::create(['name' => 'Pump 2', 'description' => 'Bilge B']);

    $sensor = SensorFactory::create([
        'name' => 'SensorA', 'description' => 'one',
        'encoding_type' => 'application/pdf', 'metadata' => 'http://x',
    ]);
    $op = ObservedPropertyFactory::create([
        'name' => 'Temperature', 'definition' => 'http://example.org/temp', 'description' => 'temp',
    ]);

    DatastreamFactory::create([
        'name' => 'DS-A', 'description' => 'first',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'http://x'],
        'observation_type' => 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
        'thing_id' => $thing->id, 'sensor_id' => $sensor->id, 'observed_property_id' => $op->id,
    ]);
    DatastreamFactory::create([
        'name' => 'DS-B', 'description' => 'second',
        'unit_of_measurement' => ['name' => 'C', 'symbol' => 'C', 'definition' => 'http://x'],
        'observation_type' => 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
        'thing_id' => $thing->id, 'sensor_id' => $sensor->id, 'observed_property_id' => $op->id,
    ]);

    $location = LocationFactory::create([
        'name' => 'Site A', 'description' => 'point',
        'encoding_type' => 'application/geo+json',
        'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
    ]);
    $thing->locations()->attach($location->id);
});

it('inlines Datastreams under a Thing via $expand=Datastreams', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams']));

    $response->assertOk();
    $value = sta($response)->value();
    expect($value[0])->toHaveKey('Datastreams');
    expect($value[0])->not->toHaveKey('Datastreams@iot.navigationLink');
    // Inline-expanded collections are bare JSON arrays (OGC § 9.4.3 / reference server),
    // not the top-level `{ @iot.count, value }` envelope.
    expect($value[0]['Datastreams'])->toBeArray()->toHaveCount(2);
})->group('integration');

it('inlines multiple navigations with $expand=Datastreams,Locations', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams,Locations']));

    $response->assertOk();
    $first = sta($response)->value()[0];
    expect($first)->toHaveKey('Datastreams');
    expect($first)->toHaveKey('Locations');
    expect($first['Locations'])->toBeArray()->toHaveCount(1);
})->group('integration');

it('applies a nested $top inside the expand', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams($top=1)']));

    $response->assertOk();
    expect(sta($response)->value()[0]['Datastreams'])->toBeArray()->toHaveCount(1);
})->group('integration');

it('applies a nested $filter inside the expand', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => "Datastreams(\$filter=name eq 'DS-A')"]));

    $response->assertOk();
    expect(sta($response)->value()[0]['Datastreams'])->toHaveCount(1);
    expect(sta($response)->value()[0]['Datastreams'][0]['name'])->toBe('DS-A');
})->group('integration');

it('combines multiple nested options separated by ;', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => "Datastreams(\$filter=name eq 'DS-B';\$top=5)"]));

    $response->assertOk();
    expect(sta($response)->value()[0]['Datastreams'])->toHaveCount(1);
    expect(sta($response)->value()[0]['Datastreams'][0]['name'])->toBe('DS-B');
})->group('integration');

it('supports nested $expand up to the configured depth', function (): void {
    // depth 2 — `Things($expand=Datastreams($expand=Sensor))`
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams($expand=Sensor)']));

    $response->assertOk();
    $datastreams = sta($response)->value()[0]['Datastreams'];
    expect($datastreams[0])->toHaveKey('Sensor');
    expect($datastreams[0])->not->toHaveKey('Sensor@iot.navigationLink');
    expect($datastreams[0]['Sensor']['name'])->toBe('SensorA');
})->group('integration');

it('rejects nested $expand beyond the depth limit with STA-400', function (): void {
    // depth 3 with the default limit of 2.
    $response = $this->getJson('/v1.1/Things?'.http_build_query([
        '$expand' => 'Datastreams($expand=Sensor($expand=Datastreams))',
    ]));

    $response->assertStatus(400);
    $sta = sta($response);
    expect($sta->errorCode())->toBe('STA-400');
    expect($sta->errorTarget())->toBe('$expand');
    expect($sta->errorMessage())->toContain('depth');
})->group('integration');

it('rejects an unknown navigation property with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Unknown']));

    $response->assertStatus(400);
    $sta = sta($response);
    expect($sta->errorCode())->toBe('STA-400');
    expect($sta->errorTarget())->toBe('$expand');
    expect($sta->errorMessage())->toContain('Unknown');
})->group('integration');

it('preserves $expand on the @iot.nextLink', function (): void {
    for ($i = 0; $i < 12; $i++) {
        ThingFactory::create(['name' => 'Bulk', 'description' => "row {$i}"]);
    }
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams', '$top' => 5]));

    $response->assertOk();
    $body = sta($response)->body();
    expect($body)->toHaveKey('@iot.nextLink');
    expect(sta($response)->iotNextLink())->toContain('$expand=Datastreams');
})->group('integration');

it('inlines parent Thing under each Datastream via $expand=Thing on the Datastreams endpoint', function (): void {
    $response = $this->getJson('/v1.1/Datastreams?'.http_build_query(['$expand' => 'Thing']));

    $response->assertOk();
    $value = sta($response)->value();
    expect($value[0])->toHaveKey('Thing');
    expect($value[0])->not->toHaveKey('Thing@iot.navigationLink');
    expect($value[0]['Thing']['name'])->toBe('Pump 1');
})->group('integration');

it('omits the inline count unless $count=true is requested', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams']));

    $response->assertOk();
    $first = sta($response)->value()[0];
    expect($first['Datastreams'])->toBeArray();
    // Emit-on-request (reference-server policy): no annotation without nested $count=true.
    expect($first)->not->toHaveKey('Datastreams@iot.count');
})->group('integration');

it('emits <Rel>@iot.count beside the bare array on nested $count=true', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams($count=true)']));

    $response->assertOk();
    $first = sta($response)->value()[0];
    expect($first['Datastreams'])->toBeArray()->toHaveCount(2);
    expect($first['Datastreams@iot.count'])->toBe(2);
})->group('integration');

it('reports the full filtered total for $count=true, ignoring a nested $top', function (): void {
    // Two datastreams exist; $top=1 pages the inlined array but the inline
    // count is the full matching total (OGC § 9.4.3 / OData inline count).
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams($top=1;$count=true)']));

    $response->assertOk();
    $first = sta($response)->value()[0];
    expect($first['Datastreams'])->toHaveCount(1);
    expect($first['Datastreams@iot.count'])->toBe(2);
})->group('integration');

it('counts only the filter-matching rows for $count=true', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => "Datastreams(\$filter=name eq 'DS-A';\$count=true)"]));

    $response->assertOk();
    $first = sta($response)->value()[0];
    expect($first['Datastreams'])->toHaveCount(1);
    expect($first['Datastreams@iot.count'])->toBe(1);
})->group('integration');

it('emits the inline count on a nested-depth $count=true', function (): void {
    $dsA = DB::connection('pgsql_sta')->table('datastreams')->where('name', 'DS-A')->value('id');
    $foi = FeatureOfInterestFactory::create();
    ObservationFactory::create(['datastream_id' => $dsA, 'feature_of_interest_id' => $foi->id]);
    ObservationFactory::create(['datastream_id' => $dsA, 'feature_of_interest_id' => $foi->id]);
    ObservationFactory::create(['datastream_id' => $dsA, 'feature_of_interest_id' => $foi->id]);

    $response = $this->getJson('/v1.1/Things?'.http_build_query([
        '$expand' => 'Datastreams($expand=Observations($count=true))',
    ]));

    $response->assertOk();
    /** @var list<array<string, mixed>> $datastreams */
    $datastreams = sta($response)->value()[0]['Datastreams'];
    $dsARow = [];
    foreach ($datastreams as $row) {
        if (($row['name'] ?? null) === 'DS-A') {
            $dsARow = $row;
            break;
        }
    }
    expect($dsARow['Observations'])->toBeArray()->toHaveCount(3);
    expect($dsARow['Observations@iot.count'])->toBe(3);
})->group('integration');

it('projects an expanded child collection to a nested $select', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams($select=name)']));

    $response->assertOk();
    /** @var array<string, mixed> $datastream */
    $datastream = sta($response)->value()[0]['Datastreams'][0];

    // Only the selected property survives, alongside the mandatory OGC
    // bookkeeping (OGC 15-078r6 § 9.4.3 + § 9.4.4).
    expect($datastream)->toHaveKeys(['@iot.id', '@iot.selfLink', 'name']);
    expect($datastream)->not->toHaveKey('description');
    expect($datastream)->not->toHaveKey('unitOfMeasurement');
    expect($datastream)->not->toHaveKey('Sensor@iot.navigationLink');
})->group('integration');

it('projects @iot.id and name on an expanded singleton (the reported bug)', function (): void {
    $response = $this->getJson('/v1.1/Datastreams?'.http_build_query([
        '$expand' => 'Sensor($select=@iot.id,name)',
    ]));

    $response->assertOk();
    /** @var array<string, mixed> $sensor */
    $sensor = sta($response)->value()[0]['Sensor'];

    expect($sensor)->toHaveKeys(['@iot.id', '@iot.selfLink', 'name']);
    expect($sensor['name'])->toBe('SensorA');
    expect($sensor)->not->toHaveKey('description');
    expect($sensor)->not->toHaveKey('metadata');
    expect($sensor)->not->toHaveKey('encodingType');
})->group('integration');

it('combines an outer $filter with a nested $select on an expanded singleton', function (): void {
    // The exact shape justinschembri reported on the testbed bug thread.
    $response = $this->getJson('/v1.1/Datastreams?'.http_build_query([
        '$filter' => "name eq 'DS-A'",
        '$expand' => 'Sensor($select=@iot.id,name)',
    ]));

    $response->assertOk();
    $value = sta($response)->value();
    expect($value)->toHaveCount(1);
    expect($value[0]['name'])->toBe('DS-A');
    expect($value[0]['Sensor'])->toHaveKeys(['@iot.id', '@iot.selfLink', 'name']);
    expect($value[0]['Sensor'])->not->toHaveKey('metadata');
})->group('integration');

it('folds a nested $expand into a sibling nested $select (expand implies select)', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query([
        '$expand' => 'Datastreams($select=name;$expand=Sensor($select=name))',
    ]));

    $response->assertOk();
    /** @var array<string, mixed> $datastream */
    $datastream = sta($response)->value()[0]['Datastreams'][0];

    // `name` was selected; `Sensor` survives because it was expanded even
    // though it was not named in the sibling `$select` (OGC § 9.4.4).
    expect($datastream)->toHaveKeys(['@iot.id', '@iot.selfLink', 'name', 'Sensor']);
    expect($datastream)->not->toHaveKey('description');
    // The grandchild is projected to its own nested `$select`.
    expect($datastream['Sensor'])->toHaveKeys(['@iot.id', '@iot.selfLink', 'name']);
    expect($datastream['Sensor'])->not->toHaveKey('metadata');
})->group('integration');

it('rejects an unknown property in a nested $select with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams($select=bogus)']));

    $response->assertStatus(400);
    $sta = sta($response);
    expect($sta->errorCode())->toBe('STA-400');
    expect($sta->errorTarget())->toBe('$select');
    expect($sta->errorMessage())->toContain('bogus');
})->group('integration');

it('applies a nested $orderby inside $expand (STA-010c follow-up)', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams($orderby=name desc)']));

    $response->assertOk();
    $value = sta($response)->value();
    $first = $value[0] ?? null;
    $datastreams = is_array($first) && isset($first['Datastreams']) && is_array($first['Datastreams'])
        ? $first['Datastreams']
        : [];
    $names = array_map(
        static function (mixed $ds): string {
            $name = is_array($ds) ? ($ds['name'] ?? null) : null;

            return is_string($name) ? $name : '';
        },
        $datastreams,
    );
    // name desc → DS-B before DS-A.
    expect($names)->toBe(['DS-B', 'DS-A']);
})->group('integration');

it('rejects a nested $orderby on an unknown property with STA-400', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => 'Datastreams($orderby=bogus)']));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$expand');
})->group('integration');
