<?php

declare(strict_types=1);
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/**
 * SQL injection guard — the single most important test in STA-010a.
 *
 * Per RULES.md R5.5 the OData parser must produce parameter-bound query
 * builder calls and **never** concatenate user input into SQL. This test
 * fires a dedicated injection payload at the public endpoint and asserts:
 *
 *   1. The request returns either STA-400 (the parser rejected it) or
 *      200 with zero matches (Postgres treats the injection text as a
 *      regular string literal). Both outcomes prove the table was not
 *      destroyed.
 *   2. The `things` row count is unchanged after the request — the
 *      injection text never reached Postgres as SQL.
 *
 * Spec/policy reference: RULES.md R5.5, R6, ADR-0013.
 */
beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');

    ThingFactory::create(['name' => 'Existing', 'description' => 'Row that must survive']);
});

it('does not drop the table when the filter contains a DROP TABLE attack', function (): void {
    $injection = "name eq '; DROP TABLE things;--'";

    $countBefore = (int) DB::connection('pgsql_sta')->table('things')->count();
    expect($countBefore)->toBe(1);

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => $injection]));

    // Either path is safe: Postgres treated it as a literal string
    // (returns 200 with zero matches) or the parser rejected it.
    expect($response->status())->toBeIn([200, 400]);

    $countAfter = (int) DB::connection('pgsql_sta')->table('things')->count();
    expect($countAfter)->toBe($countBefore);

    // Verify the table itself still exists by reading the column metadata.
    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'things'",
    );
    expect($columns)->not->toBeEmpty();
})->group('integration');

it('treats escaped-quote injection as a literal string', function (): void {
    // Doubled-quote escape — `'\\'; DROP'` in URL → `'''; DROP'` after one
    // decode → an OData string literal containing a single quote.
    $injection = "name eq '\\''; DROP TABLE things;--'";

    $countBefore = (int) DB::connection('pgsql_sta')->table('things')->count();

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => $injection]));

    expect($response->status())->toBeIn([200, 400]);

    $countAfter = (int) DB::connection('pgsql_sta')->table('things')->count();
    expect($countAfter)->toBe($countBefore);
})->group('integration');

it('does not UPDATE rows when the filter contains an UPDATE attack', function (): void {
    $injection = "name eq 'a'; UPDATE things SET name=''";

    $rowBefore = DB::connection('pgsql_sta')->table('things')->where('id', 1)->first();
    expect($rowBefore)->not->toBeNull();
    /** @var object{name: string} $rowBefore */
    expect($rowBefore->name)->toBe('Existing');

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => $injection]));

    expect($response->status())->toBeIn([200, 400]);

    $rowAfter = DB::connection('pgsql_sta')->table('things')->where('id', 1)->first();
    expect($rowAfter)->not->toBeNull();
    /** @var object{name: string} $rowAfter */
    expect($rowAfter->name)->toBe('Existing');
})->group('integration');

it('does not allow boolean injection through a numeric filter', function (): void {
    $injection = 'id eq 1 OR 1=1; DROP TABLE things;--';

    $countBefore = (int) DB::connection('pgsql_sta')->table('things')->count();

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => $injection]));

    // Whatever the response, the table must still exist.
    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'things'",
    );
    expect($columns)->not->toBeEmpty();

    $countAfter = (int) DB::connection('pgsql_sta')->table('things')->count();
    expect($countAfter)->toBe($countBefore);
})->group('integration');

it('does not drop the table when a nested $expand $filter contains a DROP TABLE attack (STA-010b)', function (): void {
    // The most important STA-010b security test — the nested `$filter`
    // inside an `$expand` clause runs through the SAME QueryBuilderVisitor
    // chokepoint and inherits the same parameter-binding guarantee. The
    // injection text should never reach Postgres as SQL; the related
    // entity's table must survive.
    $injection = "Datastreams(\$filter=name eq '; DROP TABLE datastreams;--')";

    $datastreamsBefore = (int) DB::connection('pgsql_sta')->table('datastreams')->count();
    $thingsBefore = (int) DB::connection('pgsql_sta')->table('things')->count();

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$expand' => $injection]));

    // Either 200 (Postgres treats it as a literal string, zero Datastreams
    // matched) or 400 (parser rejected). Both prove the SQL never ran.
    expect($response->status())->toBeIn([200, 400]);

    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'datastreams'",
    );
    expect($columns)->not->toBeEmpty();

    $datastreamsAfter = (int) DB::connection('pgsql_sta')->table('datastreams')->count();
    $thingsAfter = (int) DB::connection('pgsql_sta')->table('things')->count();
    expect($datastreamsAfter)->toBe($datastreamsBefore);
    expect($thingsAfter)->toBe($thingsBefore);
})->group('integration');

it('does not drop the table when $orderby contains a DROP TABLE attack (STA-010c)', function (): void {
    // R5.5 — the OrderByPlanner emits parameter-safe `orderBy($column,
    // $direction)` calls where $column is resolved through the entity-
    // owned allowlist values (never user input). An injection payload
    // must either get rejected at the parser (no `;` token outside
    // expand context) or fail allowlist lookup with STA-400.
    $injection = 'name; DROP TABLE things;--';

    $countBefore = (int) DB::connection('pgsql_sta')->table('things')->count();

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$orderby' => $injection]));

    // STA-400 is expected — the parser rejects unrecognised tokens.
    expect($response->status())->toBe(400);
    expect(sta($response)->errorTarget())->toBe('$orderby');

    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'things'",
    );
    expect($columns)->not->toBeEmpty();

    $countAfter = (int) DB::connection('pgsql_sta')->table('things')->count();
    expect($countAfter)->toBe($countBefore);
})->group('integration');

it('does not drop the table when $select contains a DROP TABLE attack (STA-010c)', function (): void {
    // R5.5 — `$select` does not touch the SQL surface (projection lives
    // at the Resource emission boundary per ADR-0013 STA-010c
    // Subsequent Revisions decision (e)). An injection payload must
    // either parse-reject or allowlist-reject with STA-400.
    $injection = 'name); DROP TABLE things;--';

    $countBefore = (int) DB::connection('pgsql_sta')->table('things')->count();

    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$select' => $injection]));

    expect($response->status())->toBe(400);
    expect(sta($response)->errorTarget())->toBe('$select');

    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'things'",
    );
    expect($columns)->not->toBeEmpty();

    $countAfter = (int) DB::connection('pgsql_sta')->table('things')->count();
    expect($countAfter)->toBe($countBefore);
})->group('integration');

it('treats an injection payload in a geo-literal as safe (STA-010 spatial)', function (): void {
    // R5.5 — the geometry column is drawn from the entity-owned allowlist
    // (never user input) and the WKT body is passed to PostGIS as a bound
    // `?` parameter through ST_GeomFromEWKT. An injection payload smuggled
    // into the geography literal therefore reaches Postgres as a literal
    // WKT string: either it fails WKT parsing (STA-400) or matches nothing,
    // and the table survives either way.
    DB::connection('pgsql_sta')->statement('TRUNCATE thing_locations, locations RESTART IDENTITY CASCADE');

    $injection = "geo.intersects(location, geography'POINT(4.9 52.3)''); DROP TABLE locations;--')";

    $response = $this->getJson('/v1.1/Locations?'.http_build_query(['$filter' => $injection]));

    // 400 (malformed WKT after the doubled-quote decode) or 200 (Postgres
    // treated it as a literal) — both prove the injection never ran as SQL.
    expect($response->status())->toBeIn([200, 400]);

    /** @var array<int, object{column_name: string}> $columns */
    $columns = DB::connection('pgsql_sta')->select(
        "SELECT column_name FROM information_schema.columns WHERE table_name = 'locations'",
    );
    expect($columns)->not->toBeEmpty();
})->group('integration');

it('rejects an unknown property name with STA-400 (not 500)', function (): void {
    // A property name that would otherwise look like a column is rejected
    // because Thing::odataProperties() does not list it. This is the
    // load-bearing allow-list per ADR-0013: a column never makes it into
    // the SQL unless the entity opted it in.
    $response = $this->getJson('/v1.1/Things?'.http_build_query(['$filter' => 'created_at gt 2025-01-01T00:00:00Z']));

    $response->assertStatus(400);
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$filter');
})->group('integration');
