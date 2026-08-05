<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\ConformanceRun;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * STA-043 — GET /v1.1/conformance/runs/{id} acceptance suite.
 *
 * Spec §3.6 acceptance criteria covered here:
 *   - GET runs/{id} returns the structured run detail
 *   - Unknown id → 404 via OGC error envelope
 *   - report_url present only when status=completed AND file exists
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql is required for the conformance HTTP tests.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();

    DB::connection('pgsql_sta')->statement('TRUNCATE conformance_runs RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('returns the full run detail for a completed run', function (): void {
    $reportPath = tempnam(sys_get_temp_dir(), 'sta-report-').'.html';
    expect($reportPath)->toBeString();
    file_put_contents($reportPath, '<!doctype html><html><body>ok</body></html>');

    $base = CarbonImmutable::create(2026, 5, 21, 10, 0, 0, 'UTC');
    assert($base instanceof CarbonImmutable);

    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_COMPLETED,
        'queued_at' => $base,
        'started_at' => $base->addSeconds(1),
        'finished_at' => $base->addSeconds(31),
        'duration_ms' => 30_000,
        'overall' => 'pass',
        'summary' => ['passed' => 9, 'failed' => 0, 'warnings' => 0, 'skipped' => 0],
        'scenarios' => [['name' => 'core', 'status' => 'pass']],
        'oracle_url' => null,
        'oracle_diff' => null,
        'report_path' => $reportPath,
    ])->save();
    /** @var string $id */
    $id = $run->id;

    try {
        /** @var TestResponse<Response> $response */
        $response = $this->getJson('/v1.1/conformance/runs/'.$id);
        $response->assertOk();

        $body = sta($response)->body();
        expect($body['id'])->toBe($id);
        expect($body['status'])->toBe('completed');
        expect($body['overall'])->toBe('pass');
        expect($body['duration_ms'])->toBe(30_000);
        // reason: Postgres JSONB does not preserve key insertion order;
        // assert key membership + value equality without pinning order.
        expect($body['summary'])->toBeArray();
        /** @var array<string, mixed> $summary */
        $summary = $body['summary'];
        expect($summary['passed'])->toBe(9);
        expect($summary['failed'])->toBe(0);
        expect($summary['warnings'])->toBe(0);
        expect($summary['skipped'])->toBe(0);

        /** @var list<array<string, mixed>> $scenarios */
        $scenarios = $body['scenarios'];
        expect($scenarios)->toHaveCount(1);
        expect($scenarios[0]['name'])->toBe('core');

        expect($body)->toHaveKey('report_url');
        expect($body['report_url'])->toBeString();
        /** @var string $reportUrl */
        $reportUrl = $body['report_url'];
        expect($reportUrl)->toContain('/conformance/runs/'.$id.'/report.html');
    } finally {
        @unlink($reportPath);
    }
})->group('integration');

it('returns 404 for an unknown id', function (): void {
    $unknown = (string) Str::uuid();

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs/'.$unknown);
    $response->assertStatus(404);

    $body = sta($response)->body();
    expect($body)->toHaveKey('error');
    /** @var array<string, mixed> $error */
    $error = $body['error'];
    expect($error)->toHaveKey('code');
    expect($error['code'])->toBe('STA-404');
})->group('integration');

it('returns null report_url for a queued run', function (): void {
    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_QUEUED,
        'queued_at' => CarbonImmutable::now('UTC'),
    ])->save();
    /** @var string $id */
    $id = $run->id;

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs/'.$id);
    $response->assertOk();

    $body = sta($response)->body();
    expect($body['status'])->toBe(ConformanceRun::STATUS_QUEUED);
    expect($body['report_url'])->toBeNull();
})->group('integration');
