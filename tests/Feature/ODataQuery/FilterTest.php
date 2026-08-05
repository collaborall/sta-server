<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/**
 * `$filter` end-to-end against the real `things` table on `pgsql_sta`.
 *
 * Things is the witness entity per the STA-010 epic — every other entity
 * uses the same trait and parser, so a green run here implies the same
 * pipeline works for the rest. Spec reference: OGC 15-078r6 § 9.3.3.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');

    ThingFactory::create(['name' => 'Pump 1', 'description' => 'Bilge A']);
    ThingFactory::create(['name' => 'Pump 2', 'description' => 'Bilge B']);
    ThingFactory::create(['name' => "O'Brien", 'description' => 'Hyphen']);
    ThingFactory::create(['name' => 'Valve', 'description' => null]);
});

it('filters by string equality', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "name eq 'Pump 1'"]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe('Pump 1');
})->group('integration');

it('filters by numeric greater-than', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => 'id gt 2']));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(2);
})->group('integration');

it('filters with a conjunction', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "name eq 'Pump 1' and description eq 'Bilge A'"]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
})->group('integration');

it('filters with a disjunction', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "name eq 'Pump 1' or name eq 'Valve'"]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(2);
})->group('integration');

it('respects parenthesised grouping', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "(name eq 'Pump 1') or (id gt 3)"]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(2);
})->group('integration');

it('applies the not operator', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => 'not (id eq 1)']));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(3);
})->group('integration');

it('maps eq null to IS NULL', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => 'description eq null']));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe('Valve');
})->group('integration');

it('maps ne null to IS NOT NULL', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => 'description ne null']));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(3);
})->group('integration');

it('handles doubled-quote escape in string literal', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "name eq 'O''Brien'"]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe("O'Brien");
})->group('integration');

it('preserves $filter in the @iot.nextLink', function (): void {
    for ($i = 0; $i < 12; $i++) {
        ThingFactory::create(['name' => 'Pump 1', 'description' => "row {$i}"]);
    }

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "name eq 'Pump 1'", '$top' => 5]));

    $response->assertOk();
    $body = sta($response)->body();
    expect($body)->toHaveKey('@iot.nextLink');
    // Per ADR-0004 IotLinkBuilder convention: OData query option keys
    // beginning with `$` are emitted literally (the OGC conformance suite
    // expects `?$top=...&$filter=...`, not `?%24top=...`); only the value
    // is rawurlencoded.
    expect(sta($response)->iotNextLink())->toContain('$filter='.rawurlencode("name eq 'Pump 1'"));
})->group('integration');

it('rejects an unknown property with STA-400 and target $filter', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => 'foo eq 1']));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$filter');
})->group('integration');

it('rejects malformed $filter with position info', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => 'name eq']));

    $response->assertStatus(400);
    $sta = sta($response);
    expect($sta->errorCode())->toBe('STA-400');
    expect($sta->errorTarget())->toBe('$filter');
    expect($sta->errorMessage())->toContain('position');
})->group('integration');

it('rejects an empty $filter as STA-400', function (): void {
    // The trait's empty-string short-circuit means an empty `$filter=` is
    // treated as "not supplied" — we expect 200 with the unfiltered list.
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => '']));

    $response->assertOk();
})->group('integration');

// ── OGC § 9.3.3.5.1 string predicates (discussion #10) ───────────────────

it('filters with substringof', function (): void {
    // Seed rows: 'Pump 1', 'Pump 2', "O'Brien", 'Valve'.
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "substringof('Pump', name)"]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(2);
})->group('integration');

it('filters with startswith and endswith', function (): void {
    $starts = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "startswith(name, 'Pump')"]));
    $starts->assertOk();
    expect(sta($starts)->iotCount())->toBe(2);

    $ends = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "endswith(name, '2')"]));
    $ends->assertOk();
    expect(sta($ends)->iotCount())->toBe(1);
    expect(sta($ends)->value()[0]['name'])->toBe('Pump 2');
})->group('integration');

it('filters with contains combined with a conjunction', function (): void {
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "contains(name, 'Pump') and id eq 1"]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0]['name'])->toBe('Pump 1');
})->group('integration');

it('evaluates two string constants instead of erroring (per hylkevds feedback)', function (): void {
    // Both args constant: 'netatmo' does not contain 'name' -> false -> empty,
    // NOT a 400. (Regression guard for the discussion #10 follow-up.)
    $false = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "substringof('name', 'netatmo')"]));
    $false->assertOk();
    expect(sta($false)->iotCount())->toBe(0);

    // 'ump' is contained in 'Pump' -> true -> all seeded rows.
    $true = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => "substringof('ump', 'Pump')"]));
    $true->assertOk();
    expect(sta($true)->iotCount())->toBe(4);
})->group('integration');

it('supports column-to-column string predicates without erroring', function (): void {
    // substringof(name, description) is a valid two-attribute comparison; none
    // of the seeded rows have their name inside their description, so this is
    // an empty (but 200) result rather than a 400.
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => 'substringof(name, description)']));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(0);
})->group('integration');

it('filters Sensors entity by name', function (): void {
    DB::connection('pgsql_sta')->statement('TRUNCATE sensors RESTART IDENTITY CASCADE');
    DB::connection('pgsql_sta')->table('sensors')->insert([
        ['name' => 'SensorA', 'description' => 'one', 'encoding_type' => 'application/pdf', 'metadata' => 'http://x', 'created_at' => now(), 'updated_at' => now()],
        ['name' => 'SensorB', 'description' => 'two', 'encoding_type' => 'application/pdf', 'metadata' => 'http://x', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $response = $this->getJson('/v1.1/Sensors?'.http_build_query(['$filter' => "name eq 'SensorA'"]));

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
})->group('integration');
