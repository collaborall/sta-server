<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\ConformanceRun;
use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Collaborall\TestbedSensordataServer\Jobs\RunConformanceJob;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

require_once dirname(__DIR__, 4).'/docs/integration/ant-backend/app/Modules/SensorThings/Http/Middleware/StaGate.php';

use App\Modules\SensorThings\Http\Middleware\StaGate;

/*
 * STA-043 — POST /v1.1/conformance/runs acceptance suite.
 *
 * Spec §3.6 acceptance criteria covered here:
 *   1. POST returns 202 + valid UUID
 *   2. row visible in conformance_runs with status=queued
 *   3. RunConformanceJob is dispatched
 *   4. sta.write denied → 403
 *
 * Job state transitions and report HTML are covered in RunJobTest.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql is required for the conformance HTTP tests.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();

    DB::connection('pgsql_sta')->statement('TRUNCATE conformance_runs RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('returns 202 with a UUID when a run is queued', function (): void {
    Queue::fake();

    /** @var TestResponse<Response> $response */
    $response = $this->postJson('/v1.1/conformance/runs', []);

    $response->assertStatus(202);
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();
    expect($body)->toHaveKey('id');
    $id = $body['id'];
    expect($id)->toBeString();
    /** @var string $id */
    expect($id)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/');

    expect($body)->toHaveKey('status');
    expect($body['status'])->toBe(ConformanceRun::STATUS_QUEUED);

    expect($body)->toHaveKey('queued_at');
    expect($body['queued_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');

    expect($body)->toHaveKey('scenarios');
    expect($body['scenarios'])->toBe([]);

    expect($body)->toHaveKey('oracle_url');
    expect($body['oracle_url'])->toBeNull();
})->group('integration');

it('persists a row in conformance_runs with queued status', function (): void {
    Queue::fake();

    /** @var TestResponse<Response> $response */
    $response = $this->postJson('/v1.1/conformance/runs', []);
    $response->assertStatus(202);

    $body = sta($response)->body();
    /** @var string $id */
    $id = $body['id'];

    $stored = ConformanceRun::query()->find($id);
    expect($stored)->not->toBeNull();
    /** @var ConformanceRun $stored */
    expect($stored->status)->toBe(ConformanceRun::STATUS_QUEUED);
    expect($stored->queued_at)->not->toBeNull();
    expect($stored->started_at)->toBeNull();
    expect($stored->finished_at)->toBeNull();
})->group('integration');

it('dispatches the RunConformanceJob with the requested scenarios and oracle_url', function (): void {
    Queue::fake();

    /** @var TestResponse<Response> $response */
    $response = $this->postJson('/v1.1/conformance/runs', [
        'scenarios' => ['core', 'filter'],
        'oracle_url' => 'https://oracle.example.org/v1.1/',
    ]);
    $response->assertStatus(202);

    $body = sta($response)->body();
    /** @var string $id */
    $id = $body['id'];

    expect($body['scenarios'])->toBe(['core', 'filter']);
    expect($body['oracle_url'])->toBe('https://oracle.example.org/v1.1/');

    Queue::assertPushed(RunConformanceJob::class, fn (RunConformanceJob $job): bool => $job->run->id === $id
        && $job->scenarios === ['core', 'filter']
        && $job->oracleUrl === 'https://oracle.example.org/v1.1/');
})->group('integration');

it('rejects a non-array scenarios field with 400', function (): void {
    Queue::fake();

    /** @var TestResponse<Response> $response */
    $response = $this->postJson('/v1.1/conformance/runs', [
        'scenarios' => 'core,filter',
    ]);
    $response->assertStatus(400);

    Queue::assertNothingPushed();
})->group('integration');

it('rejects an invalid oracle_url with 400', function (): void {
    Queue::fake();

    /** @var TestResponse<Response> $response */
    $response = $this->postJson('/v1.1/conformance/runs', [
        'oracle_url' => 'not-a-url',
    ]);
    $response->assertStatus(400);

    Queue::assertNothingPushed();
})->group('integration');

it('denies a caller without sta.write on the POST route', function (): void {
    // Gate-denial exercises the integration's StaGate middleware
    // directly because the package itself does not bind the Gate.
    Gate::define('sta.read', fn (): bool => true);
    Gate::define('sta.write', fn (): bool => false);

    $request = Request::create('/v1.1/conformance/runs', 'POST');
    $route = new Route(['POST'], '/v1.1/conformance/runs', []);
    $route->name('sensorthings.conformance.store');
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
    expect($exception->getMessage())->toContain('sta.write');

    // Sanity: conformance.store is not on the bypass list.
    $reflection = new ReflectionClass(StaGate::class);
    $bypass = $reflection->getReflectionConstant('BYPASS_ROUTES');
    assert($bypass instanceof ReflectionClassConstant);
    /** @var array<int, string> $bypassValue */
    $bypassValue = $bypass->getValue();
    expect($bypassValue)->not->toContain('sensorthings.conformance.store');
})->group('integration');
