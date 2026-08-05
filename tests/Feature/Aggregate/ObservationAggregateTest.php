<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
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

// reason: see StatsTest — the integration-side StaGate ships outside the
// package's PSR-4 roots; the alias keeps the FQCN out of the test body.
use App\Modules\SensorThings\Http\Middleware\StaGate;

/*
 * Acceptance suite for docs/management-api-spec.md §10 (ADR-0022): the
 * Observation aggregation / downsampling endpoint
 * `GET /v1.1/observations/aggregate`.
 *
 * Exercises the real pgsql_sta TimescaleDB connection (like StatsTest) so
 * `time_bucket` + the JSONB `result` numeric cast run for real. Each test
 * truncates first so bucket counts are deterministic.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for the aggregate endpoint integration tests.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();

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
 * Seed one Datastream wired to its required parents, returning the
 * Datastream id + a FeatureOfInterest id for observation inserts.
 *
 * @return array{datastream_id: int, foi_id: int}
 */
function aggSeedDatastream(): array
{
    $datastreamId = DatastreamFactory::create([
        'thing_id' => ThingFactory::create()->id,
        'sensor_id' => SensorFactory::create()->id,
        'observed_property_id' => ObservedPropertyFactory::create()->id,
    ])->id;

    return [
        'datastream_id' => $datastreamId,
        'foi_id' => FeatureOfInterestFactory::create()->id,
    ];
}

/**
 * Insert an observation at a fixed UTC instant with a known numeric result.
 */
function aggObservation(int $datastreamId, int $foiId, string $iso, float $result): void
{
    $ts = CarbonImmutable::parse($iso, 'UTC');

    ObservationFactory::create([
        'datastream_id' => $datastreamId,
        'feature_of_interest_id' => $foiId,
        'phenomenon_time' => $ts,
        'result' => $result,
    ]);
}

it('returns per-bucket avg/min/max/count for an explicit interval', function (): void {
    $seed = aggSeedDatastream();
    // Bucket [00:00, 00:10) — results 10 and 20.
    aggObservation($seed['datastream_id'], $seed['foi_id'], '2026-06-01T00:01:00Z', 10.0);
    aggObservation($seed['datastream_id'], $seed['foi_id'], '2026-06-01T00:04:00Z', 20.0);
    // Bucket [00:10, 00:20) — single result 5.
    aggObservation($seed['datastream_id'], $seed['foi_id'], '2026-06-01T00:12:00Z', 5.0);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?datastreams='.$seed['datastream_id']
        .'&since=2026-06-01T00:00:00Z&until=2026-06-01T01:00:00Z&interval=600'
    );

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    expect($body['interval_seconds'])->toBe(600);
    expect($body['bucket_count'])->toBe(6);
    expect($body['since'])->toBe('2026-06-01T00:00:00Z');
    expect($body['until'])->toBe('2026-06-01T01:00:00Z');

    /** @var list<array{datastream_id: int, buckets: list<array<string, mixed>>}> $series */
    $series = $body['series'];
    expect($series)->toHaveCount(1);
    expect($series[0]['datastream_id'])->toBe($seed['datastream_id']);

    $buckets = $series[0]['buckets'];
    expect($buckets)->toHaveCount(2);

    expect($buckets[0]['bucket'])->toBe('2026-06-01T00:00:00Z');
    expect($buckets[0]['avg'])->toBe(15.0);
    expect($buckets[0]['min'])->toBe(10.0);
    expect($buckets[0]['max'])->toBe(20.0);
    expect($buckets[0]['count'])->toBe(2);

    expect($buckets[1]['bucket'])->toBe('2026-06-01T00:10:00Z');
    expect($buckets[1]['avg'])->toBe(5.0);
    expect($buckets[1]['count'])->toBe(1);
})->group('integration');

it('derives the interval from the target bucket count when interval is omitted', function (): void {
    $seed = aggSeedDatastream();
    aggObservation($seed['datastream_id'], $seed['foi_id'], '2026-06-01T00:05:00Z', 1.0);

    // 1h window / 6 target buckets = 600s raw, which is on the ladder.
    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?datastreams='.$seed['datastream_id']
        .'&since=2026-06-01T00:00:00Z&until=2026-06-01T01:00:00Z&buckets=6'
    );

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['interval_seconds'])->toBe(600);
})->group('integration');

it('snaps a derived interval up to the nearest ladder step', function (): void {
    $seed = aggSeedDatastream();
    aggObservation($seed['datastream_id'], $seed['foi_id'], '2026-06-01T00:05:00Z', 1.0);

    // 1h / 500 default buckets = 7.2s raw → snaps up to the 10s ladder step.
    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?datastreams='.$seed['datastream_id']
        .'&since=2026-06-01T00:00:00Z&until=2026-06-01T01:00:00Z'
    );

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['interval_seconds'])->toBe(10);
})->group('integration');

it('excludes non-numeric results from the aggregation', function (): void {
    $seed = aggSeedDatastream();
    aggObservation($seed['datastream_id'], $seed['foi_id'], '2026-06-01T00:01:00Z', 42.0);
    // A string result must not blow up the ::numeric cast — it is filtered.
    // `result` is an uncast JSONB column (ADR-0011), so the value is stored
    // verbatim: a bare string is invalid JSON, hence the JSON-encoded literal.
    ObservationFactory::create([
        'datastream_id' => $seed['datastream_id'],
        'feature_of_interest_id' => $seed['foi_id'],
        'phenomenon_time' => CarbonImmutable::parse('2026-06-01T00:02:00Z', 'UTC'),
        'result' => json_encode('sensor-fault'),
    ]);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?datastreams='.$seed['datastream_id']
        .'&since=2026-06-01T00:00:00Z&until=2026-06-01T01:00:00Z&interval=600'
    );

    $response->assertOk();
    $body = sta($response)->body();
    /** @var list<array{buckets: list<array{count: int, avg: float}>}> $series */
    $series = $body['series'];
    expect($series[0]['buckets'])->toHaveCount(1);
    expect($series[0]['buckets'][0]['count'])->toBe(1);
    expect($series[0]['buckets'][0]['avg'])->toBe(42.0);
})->group('integration');

it('returns an empty bucket list for a datastream with no observations', function (): void {
    $seed = aggSeedDatastream();

    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?datastreams='.$seed['datastream_id']
        .'&since=2026-06-01T00:00:00Z&until=2026-06-01T01:00:00Z&interval=600'
    );

    $response->assertOk();
    $body = sta($response)->body();
    /** @var list<array{datastream_id: int, buckets: list<mixed>}> $series */
    $series = $body['series'];
    expect($series)->toHaveCount(1);
    expect($series[0]['buckets'])->toBe([]);
})->group('integration');

it('rejects a missing datastreams option with STA-400', function (): void {
    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?since=2026-06-01T00:00:00Z&until=2026-06-01T01:00:00Z'
    );

    $response->assertStatus(400);
})->group('integration');

it('rejects an unparseable since timestamp with STA-400', function (): void {
    $seed = aggSeedDatastream();

    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?datastreams='.$seed['datastream_id']
        .'&since=not-a-date&until=2026-06-01T01:00:00Z'
    );

    $response->assertStatus(400);
})->group('integration');

it('rejects since on or after until with STA-400', function (): void {
    $seed = aggSeedDatastream();

    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?datastreams='.$seed['datastream_id']
        .'&since=2026-06-01T02:00:00Z&until=2026-06-01T01:00:00Z'
    );

    $response->assertStatus(400);
})->group('integration');

it('rejects an interval that would exceed the bucket ceiling with STA-400', function (): void {
    $seed = aggSeedDatastream();
    // 1h window at 1s buckets = 3600 buckets, above the lowered ceiling.
    config()->set('sensorthings.aggregate.max_buckets', 10);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?datastreams='.$seed['datastream_id']
        .'&since=2026-06-01T00:00:00Z&until=2026-06-01T01:00:00Z&interval=1'
    );

    $response->assertStatus(400);
})->group('integration');

it('aggregates multiple datastreams independently in request order', function (): void {
    $a = aggSeedDatastream();
    $b = aggSeedDatastream();
    aggObservation($a['datastream_id'], $a['foi_id'], '2026-06-01T00:01:00Z', 100.0);
    aggObservation($b['datastream_id'], $b['foi_id'], '2026-06-01T00:01:00Z', 200.0);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson(
        '/v1.1/observations/aggregate?datastreams='.$b['datastream_id'].','.$a['datastream_id']
        .'&since=2026-06-01T00:00:00Z&until=2026-06-01T01:00:00Z&interval=600'
    );

    $response->assertOk();
    $body = sta($response)->body();
    /** @var list<array{datastream_id: int, buckets: list<array{avg: float}>}> $series */
    $series = $body['series'];
    expect($series)->toHaveCount(2);
    // Order follows the request: b first, then a.
    expect($series[0]['datastream_id'])->toBe($b['datastream_id']);
    expect($series[0]['buckets'][0]['avg'])->toBe(200.0);
    expect($series[1]['datastream_id'])->toBe($a['datastream_id']);
    expect($series[1]['buckets'][0]['avg'])->toBe(100.0);
})->group('integration');

it('denies a caller without the sta.read ability when the StaGate runs', function (): void {
    // reason: gate enforcement lives in the host integration's StaGate
    // middleware, not the package. Exercise it directly (see StatsTest) to
    // prove the aggregate route stays gated and is NOT on BYPASS_ROUTES.
    Gate::define('sta.read', fn (): bool => false);
    Gate::define('sta.write', fn (): bool => false);

    $request = Request::create('/v1.1/observations/aggregate', 'GET');
    $route = new Route(['GET'], '/v1.1/observations/aggregate', []);
    $route->name('sensorthings.observations.aggregate');
    $request->setRouteResolver(fn (): Route => $route);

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

    $reflection = new ReflectionClass(StaGate::class);
    $bypass = $reflection->getReflectionConstant('BYPASS_ROUTES');
    expect($bypass)->not->toBeFalse();
    assert($bypass instanceof ReflectionClassConstant);
    /** @var array<int, string> $bypassValue */
    $bypassValue = $bypass->getValue();
    expect($bypassValue)->not->toContain('sensorthings.observations.aggregate');
})->group('integration');
