<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\ConformanceRun;
use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

require_once dirname(__DIR__, 4).'/docs/integration/ant-backend/app/Modules/SensorThings/Http/Middleware/StaGate.php';

use App\Modules\SensorThings\Http\Middleware\StaGate;

/*
 * STA-043 — GET /v1.1/conformance/runs acceptance suite.
 *
 * Spec §3.6 acceptance criteria covered here:
 *   - List endpoint paginates; most-recent-first
 *   - sta.read denied → 403
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql is required for the conformance HTTP tests.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();

    DB::connection('pgsql_sta')->statement('TRUNCATE conformance_runs RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/**
 * Seed N conformance runs with queued_at staggered minute-by-minute so
 * the most-recent-first ordering is unambiguous. Returns the seeded ids
 * in chronological order (oldest first) so tests can assert reversal.
 *
 * @return list<string>
 */
function seedRuns(int $n): array
{
    $ids = [];
    $base = CarbonImmutable::create(2026, 5, 21, 10, 0, 0, 'UTC');
    assert($base instanceof CarbonImmutable);

    for ($i = 0; $i < $n; $i++) {
        $run = new ConformanceRun;
        $run->forceFill([
            'status' => ConformanceRun::STATUS_COMPLETED,
            'queued_at' => $base->addMinutes($i),
            'started_at' => $base->addMinutes($i),
            'finished_at' => $base->addMinutes($i)->addSeconds(30),
            'duration_ms' => 30_000,
            'overall' => 'pass',
            'summary' => ['passed' => 9, 'failed' => 0, 'warnings' => 0, 'skipped' => 0],
        ])->save();

        /** @var string $id */
        $id = $run->id;
        $ids[] = $id;
    }

    return $ids;
}

it('returns runs newest-first in the value envelope', function (): void {
    $ordered = seedRuns(3);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs');
    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    expect($body)->toHaveKey('value');
    /** @var list<array<string, mixed>> $value */
    $value = $body['value'];
    expect($value)->toHaveCount(3);

    // Newest-first: the latest seeded id comes first.
    expect($value[0]['id'])->toBe($ordered[2]);
    expect($value[1]['id'])->toBe($ordered[1]);
    expect($value[2]['id'])->toBe($ordered[0]);
})->group('integration');

it('paginates via $top and emits @iot.nextLink when more rows exist', function (): void {
    seedRuns(5);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs?$top=2');
    $response->assertOk();

    $body = sta($response)->body();
    /** @var list<array<string, mixed>> $value */
    $value = $body['value'];
    expect($value)->toHaveCount(2);

    expect($body)->toHaveKey('@iot.nextLink');
    expect($body['@iot.nextLink'])->toBeString();
    /** @var string $next */
    $next = $body['@iot.nextLink'];
    expect($next)->toContain('$top=2');
    expect($next)->toContain('$skip=2');
})->group('integration');

it('omits @iot.nextLink on the last page', function (): void {
    seedRuns(2);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs?$top=10');
    $response->assertOk();

    $body = sta($response)->body();
    /** @var list<array<string, mixed>> $value */
    $value = $body['value'];
    expect($value)->toHaveCount(2);
    expect($body)->not->toHaveKey('@iot.nextLink');
})->group('integration');

it('emits each list item with the expected shape', function (): void {
    seedRuns(1);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs');
    $response->assertOk();

    $body = sta($response)->body();
    /** @var list<array<string, mixed>> $value */
    $value = $body['value'];
    expect($value)->toHaveCount(1);

    $item = $value[0];
    foreach (['id', 'status', 'queued_at', 'started_at', 'finished_at', 'duration_ms', 'overall', 'summary'] as $key) {
        expect($item)->toHaveKey($key);
    }
    // List shape deliberately omits the full scenarios block (see spec
    // §3.3 — detail-endpoint-only) to keep listings lightweight.
    expect($item)->not->toHaveKey('scenarios');
})->group('integration');

it('rejects $top=0 with 400', function (): void {
    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs?$top=0');
    $response->assertStatus(400);
})->group('integration');

it('denies a caller without sta.read on the list route', function (): void {
    Gate::define('sta.read', fn (): bool => false);
    Gate::define('sta.write', fn (): bool => false);

    $request = Request::create('/v1.1/conformance/runs', 'GET');
    $route = new Route(['GET'], '/v1.1/conformance/runs', []);
    $route->name('sensorthings.conformance.index');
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
})->group('integration');
