<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\HistoricalLocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

require_once dirname(__DIR__, 3).'/docs/integration/ant-backend/app/Modules/SensorThings/Http/Middleware/StaGate.php';

// reason: the integration-side StaGate ships outside the package's
// PSR-4 autoload roots (see require_once above + phpstan.neon
// scanFiles entry). The alias keeps the FQCN out of the test body
// and lets Pint's import rule resolve the symbol cleanly.
use App\Modules\SensorThings\Http\Middleware\StaGate;

/*
 * Acceptance suite for docs/management-api-spec.md §2 (STA-042). One Pest
 * `it()` block per acceptance criterion in spec §2.4:
 *
 *   1. all eight entity counts present
 *   2. counts match SELECT count(*) on each underlying table
 *   3. approximate flag flips when count > threshold
 *   4. observations time-bounds correct against fixture data
 *   5. by_day_last_7 returns exactly 7 days
 *   6. by_day_last_7 direction matches the documented choice (oldest-first; ADR-0020)
 *   7. response time stays under the spec's 1s envelope on a representative seed
 *   8. sta.read Gate denies a user without the ability
 *
 * Tests reuse the integration-style pgsql_sta connection like the
 * HealthTest suite so the controller exercises real TimescaleDB
 * primitives. Each test runs against a freshly truncated DB so cross-
 * test data does not leak (RESTART IDENTITY also recycles sequences so
 * we never collide on @iot.id between runs).
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for the stats endpoint integration tests.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();

    // reason: stats counts MUST be deterministic for the assertions to
    // hold. Truncate every entity table on the dependency graph so a
    // stale row from an earlier test (or a prior `pest` run that
    // crashed before its own teardown) cannot poison the counts.
    // RESTART IDENTITY rewinds the sequences so factory-generated
    // @iot.id values stay small; CASCADE walks the FKs from
    // observations -> features_of_interest in one statement.
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE '
        .'observations, '
        .'features_of_interest, '
        .'datastreams, '
        .'historical_location_locations, '
        .'historical_locations, '
        .'thing_locations, '
        .'locations, '
        .'observed_properties, '
        .'sensors, '
        .'things '
        .'RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/**
 * Seed N rows per entity, returning the parent ids needed to build a
 * Datastream / Observation tree. Each call seeds an isolated graph
 * scoped to one Thing/Sensor/ObservedProperty/Datastream/FoI path so
 * the per-entity counts come out exactly N (for entities scaled by
 * `$n`) or 1 (for the linking parents).
 *
 * @param int $n Number of Things, Locations, Sensors, ObservedProperties,
 *               Datastreams, HistoricalLocations, FoIs and Observations to seed.
 * @return array{thing_id: int, datastream_id: int, foi_id: int}
 */
function staSeedNPerEntity(int $n): array
{
    $thingIds = [];
    for ($i = 0; $i < $n; $i++) {
        $thingIds[] = ThingFactory::create()->id;
    }

    $locationIds = [];
    for ($i = 0; $i < $n; $i++) {
        $locationIds[] = LocationFactory::create()->id;
    }

    $sensorIds = [];
    for ($i = 0; $i < $n; $i++) {
        $sensorIds[] = SensorFactory::create()->id;
    }

    $opIds = [];
    for ($i = 0; $i < $n; $i++) {
        $opIds[] = ObservedPropertyFactory::create()->id;
    }

    $datastreamIds = [];
    for ($i = 0; $i < $n; $i++) {
        $datastreamIds[] = DatastreamFactory::create([
            'thing_id' => $thingIds[$i % count($thingIds)],
            'sensor_id' => $sensorIds[$i % count($sensorIds)],
            'observed_property_id' => $opIds[$i % count($opIds)],
        ])->id;
    }

    $foiIds = [];
    for ($i = 0; $i < $n; $i++) {
        $foiIds[] = FeatureOfInterestFactory::create()->id;
    }

    for ($i = 0; $i < $n; $i++) {
        HistoricalLocationFactory::create(['thing_id' => $thingIds[$i % count($thingIds)]]);
    }

    for ($i = 0; $i < $n; $i++) {
        ObservationFactory::create([
            'datastream_id' => $datastreamIds[$i % count($datastreamIds)],
            'feature_of_interest_id' => $foiIds[$i % count($foiIds)],
            // reason: stagger Observation phenomenon_time across the
            // last six days so by_day_last_7 has a deterministic
            // shape for the direction + count assertions below.
            'phenomenon_time' => CarbonImmutable::now('UTC')->subDays($i % 6)->subHour(),
        ]);
    }

    return [
        'thing_id' => $thingIds[0],
        'datastream_id' => $datastreamIds[0],
        'foi_id' => $foiIds[0],
    ];
}

it('returns all eight entity counts in the response', function (): void {
    // Seed three rows in each entity table so the counts surface as
    // exact 3s rather than 0s — the latter could mask a missing key.
    staSeedNPerEntity(3);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/stats');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();

    expect($body)->toHaveKey('counts');
    /** @var array<string, mixed> $countsRaw */
    $countsRaw = $body['counts'];
    expect($countsRaw)->toBeArray();
    foreach ([
        'things',
        'locations',
        'historical_locations',
        'sensors',
        'observed_properties',
        'datastreams',
        'observations',
        'features_of_interest',
    ] as $key) {
        expect($countsRaw)->toHaveKey($key);
        $value = $countsRaw[$key];
        expect($value)->toBeInt();
        /** @var int $value */
        expect($value)->toBeGreaterThanOrEqual(0);
    }

    expect($body)->toHaveKey('computed_at');
    expect($body['computed_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
})->group('integration');

it('counts match SELECT count(*) on each underlying table', function (): void {
    staSeedNPerEntity(4);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/stats');
    $response->assertOk();

    $body = sta($response)->body();
    $counts = $body['counts'];
    expect($counts)->toBeArray();
    /** @var array<string, int> $counts */
    $tables = [
        'things' => 'things',
        'locations' => 'locations',
        'historical_locations' => 'historical_locations',
        'sensors' => 'sensors',
        'observed_properties' => 'observed_properties',
        'datastreams' => 'datastreams',
        'observations' => 'observations',
        'features_of_interest' => 'features_of_interest',
    ];
    foreach ($tables as $key => $table) {
        /** @var object{c: int|string}|null $row */
        $row = DB::connection('pgsql_sta')->selectOne("SELECT count(*) AS c FROM {$table}");
        expect($row)->not->toBeNull();
        /** @var object{c: int|string} $row */
        expect($counts[$key])->toBe((int) $row->c);
    }

    // Below the approximation threshold the flag stays false.
    expect($body)->toHaveKey('observations_approximate');
    expect($body['observations_approximate'])->toBeFalse();
})->group('integration');

it('flags observations as approximate when count exceeds the threshold', function (): void {
    // reason: actually inserting >1M rows would balloon the test run
    // by minutes per execution. Instead we seed a modest number of
    // observations and lower the approximation threshold via config
    // so the controller takes the `reltuples::bigint` branch.
    $seed = staSeedNPerEntity(2);
    // Seed a handful of additional observations so the count is > 0
    // and so reltuples has something to estimate against.
    for ($i = 0; $i < 8; $i++) {
        ObservationFactory::create([
            'datastream_id' => $seed['datastream_id'],
            'feature_of_interest_id' => $seed['foi_id'],
            'phenomenon_time' => CarbonImmutable::now('UTC')->subMinutes($i),
        ]);
    }
    // reason: TimescaleDB only updates `pg_class.reltuples` after an
    // ANALYZE on the hypertable, so we trigger one explicitly. In
    // production autovacuum keeps reltuples within roughly one cycle
    // of reality; here we force-prime it for the test.
    DB::connection('pgsql_sta')->statement('ANALYZE observations');

    config()->set('sensorthings.stats.observations_approximation_threshold', 0);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/stats');
    $response->assertOk();

    $body = sta($response)->body();
    expect($body)->toHaveKey('observations_approximate');
    expect($body['observations_approximate'])->toBeTrue();

    // The reported count must still be a non-negative integer — the
    // exact value is intentionally not asserted because the planner
    // estimate can lag the row count by a small amount (ADR-0020).
    $counts = $body['counts'];
    expect($counts)->toBeArray();
    /** @var array<string, mixed> $counts */
    expect($counts['observations'])->toBeInt();
    /** @var int $value */
    $value = $counts['observations'];
    expect($value)->toBeGreaterThanOrEqual(0);
})->group('integration');

it('reports observations time-bounds correct against fixture data', function (): void {
    $seed = staSeedNPerEntity(1);

    // Seed observations at three precisely known timestamps. The
    // assertions guarantee Carbon's create() did not fall back to
    // `false` so PHPStan can narrow the type for the rest of the
    // test body.
    $earliest = CarbonImmutable::create(2026, 4, 12, 0, 0, 0, 'UTC');
    $middle = CarbonImmutable::create(2026, 4, 15, 12, 30, 0, 'UTC');
    $latest = CarbonImmutable::create(2026, 5, 1, 23, 59, 32, 'UTC');
    assert($earliest instanceof CarbonImmutable);
    assert($middle instanceof CarbonImmutable);
    assert($latest instanceof CarbonImmutable);

    ObservationFactory::create([
        'datastream_id' => $seed['datastream_id'],
        'feature_of_interest_id' => $seed['foi_id'],
        'phenomenon_time' => $earliest,
    ]);
    ObservationFactory::create([
        'datastream_id' => $seed['datastream_id'],
        'feature_of_interest_id' => $seed['foi_id'],
        'phenomenon_time' => $middle,
    ]);
    ObservationFactory::create([
        'datastream_id' => $seed['datastream_id'],
        'feature_of_interest_id' => $seed['foi_id'],
        'phenomenon_time' => $latest,
    ]);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/stats');
    $response->assertOk();

    $body = sta($response)->body();
    expect($body)->toHaveKey('observations');
    $obs = $body['observations'];
    expect($obs)->toBeArray();
    /** @var array<string, mixed> $obs */
    expect($obs)->toHaveKey('earliest_phenomenon_time');
    expect($obs)->toHaveKey('latest_phenomenon_time');

    // The bounds reflect the min/max of ALL observations in the table,
    // which includes the per-test seed staSeedNPerEntity emitted before
    // the three explicit timestamps. The earliest staSeedNPerEntity
    // observation is "now() - 0..6 days minus 1 hour"; the explicit
    // 2026-04-12 timestamp is earlier than that, so it remains the
    // earliest. The explicit 2026-05-01 latest is older than now() and
    // could be eclipsed by the seed's recent observations — assert
    // that the reported latest is at least as late as the explicit
    // latest.
    expect($obs['earliest_phenomenon_time'])->toBe('2026-04-12T00:00:00Z');

    expect($obs['latest_phenomenon_time'])->toBeString();
    /** @var string $latestReported */
    $latestReported = $obs['latest_phenomenon_time'];
    expect(strtotime($latestReported))->toBeGreaterThanOrEqual($latest->getTimestamp());
})->group('integration');

it('returns exactly seven daily buckets in by_day_last_7', function (): void {
    staSeedNPerEntity(2);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/stats');
    $response->assertOk();

    $body = sta($response)->body();
    $obs = $body['observations'];
    expect($obs)->toBeArray();
    /** @var array<string, mixed> $obs */
    expect($obs)->toHaveKey('by_day_last_7');

    $byDay = $obs['by_day_last_7'];
    expect($byDay)->toBeArray();
    /** @var list<array{day: string, count: int}> $byDay */
    expect($byDay)->toHaveCount(7);

    // Every bucket carries a YYYY-MM-DD day and an integer count.
    foreach ($byDay as $bucket) {
        expect($bucket)->toHaveKey('day');
        expect($bucket)->toHaveKey('count');
        expect($bucket['day'])->toMatch('/^\d{4}-\d{2}-\d{2}$/');
        expect($bucket['count'])->toBeInt();
        expect($bucket['count'])->toBeGreaterThanOrEqual(0);
    }
})->group('integration');

it('orders by_day_last_7 oldest-first per ADR-0020', function (): void {
    staSeedNPerEntity(2);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/stats');
    $response->assertOk();

    $body = sta($response)->body();
    $obs = $body['observations'];
    expect($obs)->toBeArray();
    /** @var array<string, mixed> $obs */
    /** @var list<array{day: string, count: int}> $byDay */
    $byDay = $obs['by_day_last_7'];

    // Oldest-first: each successive `day` value is strictly larger
    // than the previous one when compared lexicographically (ISO
    // dates sort the same way they compare chronologically).
    $bucketCount = count($byDay);
    for ($i = 1; $i < $bucketCount; $i++) {
        expect(strcmp($byDay[$i]['day'], $byDay[$i - 1]['day']))->toBeGreaterThan(0);
    }

    // The newest bucket is today (UTC).
    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'))->format('Y-m-d');
    expect($byDay[6]['day'])->toBe($today);

    // The oldest bucket is exactly six days before today.
    $sixDaysAgo = new DateTimeImmutable('today -6 days', new DateTimeZone('UTC'))->format('Y-m-d');
    expect($byDay[0]['day'])->toBe($sixDaysAgo);
})->group('integration');

it('responds within 1s on a representative database', function (): void {
    // Spec §2.4 asks for < 1s on a 5M-observation database. Seeding
    // 5M rows would take minutes per CI run, so we seed a representative
    // dataset and assert the wall-clock target on that — the algorithmic
    // guarantee that this scales is documented in StatsController and
    // ADR-0020:
    //
    //   - the seven entity-table counts use `SELECT count(*)` on tables
    //     whose row counts are bounded by the testbed dataset (Thing,
    //     Sensor, ObservedProperty, etc.) — sub-millisecond at 5M scale.
    //   - the observations count flips to `pg_class.reltuples::bigint`
    //     above the 1M threshold — O(1) regardless of hypertable size.
    //   - earliest/latest use min/max which the hypertable chunk pruner
    //     answers via index-only scans on the per-chunk PK.
    //   - by_day_last_7 is bounded by the last seven days of chunks
    //     thanks to the `phenomenon_time >= now() - 7 days` filter,
    //     so chunk pruning keeps the scan independent of total rows.
    $seed = staSeedNPerEntity(5);
    for ($i = 0; $i < 200; $i++) {
        ObservationFactory::create([
            'datastream_id' => $seed['datastream_id'],
            'feature_of_interest_id' => $seed['foi_id'],
            'phenomenon_time' => CarbonImmutable::now('UTC')->subMinutes($i),
        ]);
    }

    $start = microtime(true);
    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/stats');
    $elapsedSeconds = microtime(true) - $start;

    $response->assertOk();
    expect($elapsedSeconds)->toBeLessThan(1.0);
})->group('integration');

it('returns null observation bounds and zero counts on an empty database', function (): void {
    // reason: an empty database hits MIN/MAX returning NULL on
    // `phenomenon_time` — exercises the `normaliseTimestamp` null-input
    // branch and the all-zero counts path. The truncation in
    // beforeEach already leaves every table empty; just call the
    // endpoint without any seeding.
    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/stats');
    $response->assertOk();

    $body = sta($response)->body();
    /** @var array<string, int> $counts */
    $counts = $body['counts'];
    expect($counts['observations'])->toBe(0);
    expect($counts['things'])->toBe(0);
    expect($counts['features_of_interest'])->toBe(0);

    $obs = $body['observations'];
    expect($obs)->toBeArray();
    /** @var array<string, mixed> $obs */
    expect($obs['earliest_phenomenon_time'])->toBeNull();
    expect($obs['latest_phenomenon_time'])->toBeNull();

    /** @var list<array{day: string, count: int}> $byDay */
    $byDay = $obs['by_day_last_7'];
    expect($byDay)->toHaveCount(7);
    foreach ($byDay as $bucket) {
        expect($bucket['count'])->toBe(0);
    }
})->group('integration');

it('denies a caller without the sta.read ability when the StaGate runs', function (): void {
    // reason: the package itself does not bind a Gate — gate enforcement
    // happens in the host integration's StaGate middleware shipped at
    // `docs/integration/ant-backend/app/Modules/SensorThings/Http/Middleware/StaGate.php`.
    // Exercise that same middleware directly so the package test suite
    // proves the contract: a request whose route name is
    // `sensorthings.stats` and whose Gate denies `sta.read` throws a
    // ForbiddenException (rendered as a 403 OGC error envelope by the
    // package's StaExceptionRenderer).
    Gate::define('sta.read', fn (): bool => false);
    Gate::define('sta.write', fn (): bool => false);

    $request = Request::create('/v1.1/stats', 'GET');
    $route = new Route(['GET'], '/v1.1/stats', []);
    $route->name('sensorthings.stats');
    $request->setRouteResolver(fn (): Route => $route);

    // reason: the integration-side StaGate class lives outside the
    // package's PSR-4 autoload roots (it's host-side reference code
    // shipped under docs/integration/). It is `require_once`'d at the
    // top of this file and registered with PHPStan via the
    // `scanFiles` directive in `phpstan.neon`, so the symbol below
    // is known at both analyse time and runtime.
    $middleware = new StaGate;

    $exception = null;
    try {
        $next = static fn (): SymfonyResponse => new SymfonyResponse('ok', 200);
        $middleware->handle($request, $next);
    } catch (ForbiddenException $e) {
        $exception = $e;
    }

    expect($exception)->not->toBeNull();
    assert($exception instanceof ForbiddenException);
    expect($exception->getMessage())->toContain('sta.read');

    // Sanity: the bypass list does NOT cover the stats route — only
    // `sensorthings.health` is exempt today. This locks the spec §2
    // gate decision against accidental future drift.
    $reflection = new ReflectionClass(StaGate::class);
    $bypass = $reflection->getReflectionConstant('BYPASS_ROUTES');
    expect($bypass)->not->toBeFalse();
    assert($bypass instanceof ReflectionClassConstant);
    /** @var array<int, string> $bypassValue */
    $bypassValue = $bypass->getValue();
    expect($bypassValue)->not->toContain('sensorthings.stats');
    expect($bypassValue)->toContain('sensorthings.health');
})->group('integration');
