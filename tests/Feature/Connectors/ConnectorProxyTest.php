<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

require_once dirname(__DIR__, 3).'/docs/integration/ant-backend/app/Modules/SensorThings/Http/Middleware/StaGate.php';

// reason: the integration-side StaGate ships outside the package's PSR-4
// autoload roots (see require_once above + phpstan.neon scanFiles entry).
// The alias keeps the FQCN out of the test body and lets Pint's import
// rule resolve the symbol cleanly. Mirrors tests/Feature/Stats/StatsTest.php.
use App\Modules\SensorThings\Http\Middleware\StaGate;
use Illuminate\Http\Client\ConnectionException;

/*
 * Acceptance suite for docs/management-api-spec.md §11 — the server-side
 * proxy for an on-prem STA Connector's /admin/* management API
 * (ConnectorProxyController).
 *
 * The connector HTTP is faked (Http::fake) so the suite never needs a live
 * connector. Coverage:
 *   - bearer token injected on a gated route, forwarded to the right path
 *   - info route forwarded WITHOUT a bearer (connector serves it ungated)
 *   - inbound query string passed through transparently
 *   - {name}/logs vs {name} and runs/stats vs runs/{id} resolve correctly
 *   - single retry on an upstream 408
 *   - connector body + status relayed verbatim (incl. non-2xx)
 *   - unknown connector → 404 OGC envelope
 *   - missing admin token (gated route) → 502 OGC envelope, target=config
 *   - connector unreachable → 502 OGC envelope, target=transport
 *   - the admin token NEVER appears in any response body (regression)
 *   - StaGate denies a caller without sta.read on a connectors.* route
 */

const CONNECTOR_TOKEN = 'super-secret-admin-token-value';
const CONNECTOR_BASE = 'https://connector1.test:8443';

beforeEach(function (): void {
    config()->set('sensorthings.connectors', [
        'sta-connector1' => [
            'base_url' => CONNECTOR_BASE,
            'admin_token' => CONNECTOR_TOKEN,
            'default_timeout' => 7,
        ],
        'no-token-connector' => [
            'base_url' => CONNECTOR_BASE,
            'admin_token' => null,
            'default_timeout' => 7,
        ],
    ]);
});

it('forwards a gated read with the bearer token to the right /admin path', function (): void {
    Http::fake([
        CONNECTOR_BASE.'/admin/health' => Http::response(['status' => 'ok'], 200),
    ]);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/connectors/sta-connector1/health');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');
    expect(sta($response)->body())->toBe(['status' => 'ok']);

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === CONNECTOR_BASE.'/admin/health'
        && $request->hasHeader('Authorization', 'Bearer '.CONNECTOR_TOKEN));
});

it('forwards the info route WITHOUT a bearer token', function (): void {
    Http::fake([
        CONNECTOR_BASE.'/admin/connector/info' => Http::response(['connector_id' => 'sta-connector1'], 200),
    ]);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/connectors/sta-connector1/info');

    $response->assertOk();
    expect(sta($response)->body())->toBe(['connector_id' => 'sta-connector1']);

    Http::assertSent(fn (ClientRequest $request): bool => $request->url() === CONNECTOR_BASE.'/admin/connector/info'
        && ! $request->hasHeader('Authorization'));
});

it('passes the inbound query string through to the connector', function (): void {
    Http::fake([
        CONNECTOR_BASE.'/admin/runs*' => Http::response(['runs' => []], 200),
    ]);

    $this->getJson('/v1.1/connectors/sta-connector1/runs?since=2026-05-21T00:00:00Z&status=error&limit=50');

    Http::assertSent(function (ClientRequest $request): bool {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return ($query['since'] ?? null) === '2026-05-21T00:00:00Z'
            && ($query['status'] ?? null) === 'error'
            && ($query['limit'] ?? null) === '50';
    });
});

it('resolves /sources/{name}/logs distinctly from /sources/{name}', function (): void {
    Http::fake([
        CONNECTOR_BASE.'/admin/sources/modbus-pomp-a/logs*' => Http::response(['lines' => []], 200),
        CONNECTOR_BASE.'/admin/sources/modbus-pomp-a' => Http::response(['name' => 'modbus-pomp-a'], 200),
    ]);

    $this->getJson('/v1.1/connectors/sta-connector1/sources/modbus-pomp-a/logs')->assertOk();
    $this->getJson('/v1.1/connectors/sta-connector1/sources/modbus-pomp-a')->assertOk();

    Http::assertSent(fn (ClientRequest $r): bool => str_starts_with($r->url(), CONNECTOR_BASE.'/admin/sources/modbus-pomp-a/logs'));
    Http::assertSent(fn (ClientRequest $r): bool => $r->url() === CONNECTOR_BASE.'/admin/sources/modbus-pomp-a');
});

it('resolves /runs/stats distinctly from /runs/{id}', function (): void {
    Http::fake([
        CONNECTOR_BASE.'/admin/runs/stats*' => Http::response(['buckets' => []], 200),
        CONNECTOR_BASE.'/admin/runs/18241' => Http::response(['id' => 18241], 200),
    ]);

    $this->getJson('/v1.1/connectors/sta-connector1/runs/stats')->assertOk();
    $this->getJson('/v1.1/connectors/sta-connector1/runs/18241')->assertOk();

    Http::assertSent(fn (ClientRequest $r): bool => str_starts_with($r->url(), CONNECTOR_BASE.'/admin/runs/stats'));
    Http::assertSent(fn (ClientRequest $r): bool => $r->url() === CONNECTOR_BASE.'/admin/runs/18241');
});

it('retries exactly once on an upstream 408', function (): void {
    Http::fakeSequence(CONNECTOR_BASE.'/admin/health')
        ->push(['error' => 'timeout'], 408)
        ->push(['status' => 'ok'], 200);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/connectors/sta-connector1/health');

    $response->assertOk();
    expect(sta($response)->body())->toBe(['status' => 'ok']);

    Http::assertSentCount(2);
});

it('relays the connector body and status verbatim on a non-2xx', function (): void {
    $connectorError = [
        'error' => [
            'code' => 'source_not_found',
            'message' => "No source named 'modbus-pomp-x' exists",
        ],
    ];
    Http::fake([
        CONNECTOR_BASE.'/admin/sources/modbus-pomp-x' => Http::response($connectorError, 404),
    ]);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/connectors/sta-connector1/sources/modbus-pomp-x');

    // The connector's own status + envelope are passed through unchanged so
    // the portal can tell this is a connector-level error.
    $response->assertStatus(404);
    expect(sta($response)->body())->toBe($connectorError);
});

it('returns a 404 OGC envelope for an unknown connector', function (): void {
    Http::fake();

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/connectors/does-not-exist/health');

    $response->assertStatus(404);
    $body = sta($response)->body();
    expect($body)->toHaveKey('error');
    /** @var array{error: array{code: string}} $body */
    expect($body['error']['code'])->toBe('STA-404');

    Http::assertNothingSent();
});

it('returns a 502 OGC envelope when the admin token is not configured', function (): void {
    Http::fake();

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/connectors/no-token-connector/health');

    $response->assertStatus(502);
    $body = sta($response)->body();
    /** @var array{error: array{code: string, target?: string}} $body */
    expect($body['error']['code'])->toBe('STA-502-CONNECTOR');
    expect($body['error']['target'] ?? null)->toBe('config');

    // No upstream call is attempted without a token on a gated route.
    Http::assertNothingSent();
});

it('returns a 502 OGC envelope with target=transport when the connector is unreachable', function (): void {
    Http::fake(fn (): never => throw new ConnectionException('Connection refused'));

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/connectors/sta-connector1/health');

    $response->assertStatus(502);
    $body = sta($response)->body();
    /** @var array{error: array{code: string, target?: string}} $body */
    expect($body['error']['code'])->toBe('STA-502-CONNECTOR');
    expect($body['error']['target'] ?? null)->toBe('transport');
});

it('never leaks the admin token in any response body', function (): void {
    // The connector (maliciously or by accident) echoes the bearer back; the
    // proxy must still never have the token in OUR response from any path it
    // controls. Here we assert the proxy-controlled error paths and the happy
    // path all keep the token out of the body.
    Http::fake([
        CONNECTOR_BASE.'/admin/health' => Http::response(['status' => 'ok'], 200),
    ]);

    $bodies = [];

    $bodies[] = $this->getJson('/v1.1/connectors/sta-connector1/health')->getContent();
    $bodies[] = $this->getJson('/v1.1/connectors/no-token-connector/health')->getContent();
    $bodies[] = $this->getJson('/v1.1/connectors/does-not-exist/health')->getContent();

    foreach ($bodies as $body) {
        expect($body)->toBeString();
        /** @var string $body */
        expect($body)->not->toContain(CONNECTOR_TOKEN);
    }
});

it('denies a caller without the sta.read ability when the StaGate runs', function (): void {
    // reason: the package itself does not bind a Gate — enforcement happens in
    // the host integration's StaGate middleware. Exercise it directly so the
    // package suite proves the contract: a connectors.* route name with a
    // denied sta.read throws ForbiddenException (rendered as a 403 OGC
    // envelope). Mirrors tests/Feature/Stats/StatsTest.php.
    Gate::define('sta.read', fn (): bool => false);
    Gate::define('sta.write', fn (): bool => false);

    $request = Request::create('/v1.1/connectors/sta-connector1/health', 'GET');
    $route = new Route(['GET'], '/v1.1/connectors/{connectorId}/health', []);
    $route->name('sensorthings.connectors.health');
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

    // The bypass list does NOT cover the connectors routes — only
    // `sensorthings.health` is exempt. Locks the gate decision against drift.
    $reflection = new ReflectionClass(StaGate::class);
    $bypass = $reflection->getReflectionConstant('BYPASS_ROUTES');
    expect($bypass)->not->toBeFalse();
    assert($bypass instanceof ReflectionClassConstant);
    /** @var array<int, string> $bypassValue */
    $bypassValue = $bypass->getValue();
    expect($bypassValue)->not->toContain('sensorthings.connectors.health');
});

/*
 * CONN-2 write proxy — POST/PUT/PATCH/DELETE + lifecycle :actions.
 * (management-api-spec.md §1.2; forwardWrite). Same Http::fake harness.
 */

it('forwards POST /sources with the body + bearer and relays 201', function (): void {
    Http::fake([
        CONNECTOR_BASE.'/admin/sources' => Http::response(
            ['name' => 'kpn-lht52', 'kind' => 'mqtt_subscribe', 'state' => 'starting'],
            201,
        ),
    ]);

    $body = [
        'name' => 'kpn-lht52',
        'kind' => 'mqtt_subscribe',
        'datastream_id' => 7,
        'config' => ['topic' => 'kpn/up', 'host' => 'mqtt.kpnthings.com', 'port' => 8883, 'payload_format' => 'raw'],
    ];

    /** @var TestResponse<Response> $response */
    $response = $this->postJson('/v1.1/connectors/sta-connector1/sources', $body);

    $response->assertStatus(201);
    expect(sta($response)->body())->toMatchArray(['name' => 'kpn-lht52']);

    Http::assertSent(function (ClientRequest $request): bool {
        $config = $request->data()['config'] ?? null;

        return $request->method() === 'POST'
            && $request->url() === CONNECTOR_BASE.'/admin/sources'
            && $request->hasHeader('Authorization', 'Bearer '.CONNECTOR_TOKEN)
            && is_array($config)
            && ($config['payload_format'] ?? null) === 'raw';
    });
});

it('forwards PUT / PATCH / DELETE to the right /admin/sources/{name} path + verb', function (): void {
    Http::fake([
        CONNECTOR_BASE.'/admin/sources/kpn-lht52' => Http::response(['name' => 'kpn-lht52'], 200),
    ]);

    $this->putJson('/v1.1/connectors/sta-connector1/sources/kpn-lht52', ['datastream_id' => 9])->assertOk();
    $this->patchJson('/v1.1/connectors/sta-connector1/sources/kpn-lht52', ['enabled' => false])->assertOk();
    $this->deleteJson('/v1.1/connectors/sta-connector1/sources/kpn-lht52')->assertOk();

    foreach (['PUT', 'PATCH', 'DELETE'] as $verb) {
        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === $verb
            && $request->url() === CONNECTOR_BASE.'/admin/sources/kpn-lht52'
            && $request->hasHeader('Authorization', 'Bearer '.CONNECTOR_TOKEN));
    }
});

it('maps lifecycle slash-actions to the connector colon syntax', function (): void {
    Http::fake([
        CONNECTOR_BASE.'/admin/sources/*' => Http::response(['state' => 'running'], 200),
    ]);

    $this->postJson('/v1.1/connectors/sta-connector1/sources/kpn-lht52/start')->assertOk();
    $this->postJson('/v1.1/connectors/sta-connector1/sources/kpn-lht52/stop')->assertOk();
    $this->postJson('/v1.1/connectors/sta-connector1/sources/kpn-lht52/test-run')->assertOk();
    $this->postJson('/v1.1/connectors/sta-connector1/sources/kpn-lht52/resync')->assertOk();

    foreach ([':start', ':stop', ':test-run', ':resync'] as $action) {
        Http::assertSent(fn (ClientRequest $request): bool => $request->method() === 'POST'
            && $request->url() === CONNECTOR_BASE.'/admin/sources/kpn-lht52'.$action);
    }
});

it('relays a connector 422 (bad config) verbatim on a write', function (): void {
    Http::fake([
        CONNECTOR_BASE.'/admin/sources' => Http::response(
            ['error' => ['code' => 'validation_error', 'message' => 'config failed validation']],
            422,
        ),
    ]);

    /** @var TestResponse<Response> $response */
    $response = $this->postJson('/v1.1/connectors/sta-connector1/sources', ['name' => 'x']);

    $response->assertStatus(422);
    /** @var array{error: array{code: string, message: string}} $body */
    $body = sta($response)->body();
    expect($body['error']['code'])->toBe('validation_error');
    expect($body['error']['message'])->toBe('config failed validation');
});

it('fails fast with 502 when a write hits a connector without an admin token', function (): void {
    Http::fake();

    $response = $this->postJson('/v1.1/connectors/no-token-connector/sources', ['name' => 'x']);

    $response->assertStatus(502);
    Http::assertNothingSent();
});

it('StaGate gates a connectors write route name on sta.write', function (): void {
    Gate::define('sta.read', fn (): bool => true);
    Gate::define('sta.write', fn (): bool => false);

    $request = Request::create('/v1.1/connectors/sta-connector1/sources', 'POST');
    $route = new Route(['POST'], '/v1.1/connectors/{connectorId}/sources', []);
    $route->name('sensorthings.connectors.sources.create');
    $request->setRouteResolver(fn (): Route => $route);

    $exception = null;
    try {
        $next = static fn (): SymfonyResponse => new SymfonyResponse('ok', 200);
        (new StaGate)->handle($request, $next);
    } catch (ForbiddenException $e) {
        $exception = $e;
    }

    expect($exception)->not->toBeNull();
    assert($exception instanceof ForbiddenException);
    expect($exception->getMessage())->toContain('sta.write');
});
