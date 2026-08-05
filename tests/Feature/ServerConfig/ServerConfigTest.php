<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

require_once dirname(__DIR__, 3).'/docs/integration/ant-backend/app/Modules/SensorThings/Http/Middleware/StaGate.php';

// reason: the integration-side StaGate ships outside the package's PSR-4
// autoload roots (see require_once above + phpstan.neon scanFiles entry). The
// alias keeps the FQCN out of the test body and lets Pint's import rule
// resolve the symbol cleanly. Same pattern as Stats/Health feature suites.
use App\Modules\SensorThings\Http\Middleware\StaGate;

/*
 * Acceptance suite for docs/management-api-spec.md §9 (E-9.1 / E-9.2):
 *
 *   1. GET returns the documented snake_case shape (every portal-read key)
 *   2. POST clamps out-of-range integers into bounds
 *   3. POST persistence is reflected by a subsequent GET (no restart)
 *   4. POST rejects an immutable / deploy-time key with a 400
 *   5. GET is denied without sta.read when the StaGate runs
 *   6. the config routes are NOT on the StaGate bypass list
 *
 * Mirrors the StatsTest harness: the integration-tagged tests truncate the
 * overrides table per-run so persisted state never leaks between tests.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for the server-config endpoint integration tests.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();

    DB::connection('pgsql_sta')->statement('TRUNCATE server_config_overrides');
});

it('returns the documented config shape under GET', function (): void {
    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/config');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    foreach ([
        'route_prefix', 'connection', 'auth_middleware', 'middleware', 'gates',
        'pagination', 'odata', 'bulk', 'links', 'extensions_required',
        'conformance', 'tenancy', 'retention',
    ] as $key) {
        expect($body)->toHaveKey($key);
    }

    expect($body['route_prefix'])->toBe('v1.1');
    /** @var array<string, mixed> $connection */
    $connection = $body['connection'];
    expect($connection['name'])->toBe('pgsql_sta');
    expect($connection['driver'])->toBe('pgsql');

    /** @var array<string, mixed> $conformance */
    $conformance = $body['conformance'];
    expect($conformance)->toHaveKey('enabled_scenarios');
    expect($conformance)->toHaveKey('schedule');
})->group('integration');

it('clamps an out-of-range value on POST', function (): void {
    /** @var TestResponse<Response> $response */
    $response = $this->postJson('/v1.1/config', ['pagination' => ['max_top' => 10_000_000]]);

    $response->assertOk();
    $body = sta($response)->body();
    /** @var array<string, int> $pagination */
    $pagination = $body['pagination'];
    expect($pagination['max_top'])->toBe(100_000);
})->group('integration');

it('persists a POST and reflects it on the next GET without a restart', function (): void {
    $this->postJson('/v1.1/config', [
        'pagination' => ['default_top' => 250],
        'conformance' => ['schedule' => '0 4 * * *'],
    ])->assertOk();

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/config');
    $response->assertOk();

    $body = sta($response)->body();
    /** @var array<string, int> $pagination */
    $pagination = $body['pagination'];
    expect($pagination['default_top'])->toBe(250);
    /** @var array<string, mixed> $conformance */
    $conformance = $body['conformance'];
    expect($conformance['schedule'])->toBe('0 4 * * *');
})->group('integration');

it('rejects an immutable key on POST with a 400 OGC envelope', function (): void {
    /** @var TestResponse<Response> $response */
    $response = $this->postJson('/v1.1/config', ['route_prefix' => 'v2.0']);

    $response->assertStatus(400);
    $body = sta($response)->body();
    expect($body)->toHaveKey('error');
})->group('integration');

it('denies GET without sta.read and denies POST without sta.write when the StaGate runs', function (): void {
    // reason: the package itself does not bind a Gate — gate enforcement lives
    // in the host integration's StaGate middleware. Exercise it directly so the
    // package suite proves the contract for both verbs, exactly like StatsTest.
    Gate::define('sta.read', fn (): bool => false);
    Gate::define('sta.write', fn (): bool => false);

    foreach ([['GET', 'sta.read'], ['POST', 'sta.write']] as [$method, $ability]) {
        $request = Request::create('/v1.1/config', $method);
        $route = new Route([$method], '/v1.1/config', []);
        $route->name($method === 'GET' ? 'sensorthings.config.show' : 'sensorthings.config.update');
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
        expect($exception->getMessage())->toContain($ability);
    }
})->group('integration');

it('does not list the config routes on the StaGate bypass list', function (): void {
    $reflection = new ReflectionClass(StaGate::class);
    $bypass = $reflection->getReflectionConstant('BYPASS_ROUTES');
    expect($bypass)->not->toBeFalse();
    assert($bypass instanceof ReflectionClassConstant);
    /** @var array<int, string> $bypassValue */
    $bypassValue = $bypass->getValue();
    expect($bypassValue)->not->toContain('sensorthings.config.show');
    expect($bypassValue)->not->toContain('sensorthings.config.update');
    expect($bypassValue)->toContain('sensorthings.health');
})->group('integration');
