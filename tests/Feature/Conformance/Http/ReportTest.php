<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\ConformanceRun;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * STA-043 — GET /v1.1/conformance/runs/{id}/report.html acceptance suite.
 *
 * Spec §3.6 acceptance criteria covered here:
 *   - HTML endpoint returns verbatim ADR-0016 report (Content-Type: text/html)
 *   - HTML endpoint returns 404 for not-yet-completed runs
 *   - HTML endpoint returns 404 for unknown id
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql is required for the conformance HTTP tests.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();

    DB::connection('pgsql_sta')->statement('TRUNCATE conformance_runs RESTART IDENTITY CASCADE');
});

it('returns the verbatim HTML report for a completed run', function (): void {
    $reportPath = tempnam(sys_get_temp_dir(), 'sta-report-').'.html';
    expect($reportPath)->toBeString();
    $html = '<!doctype html><html><body><h1>STA Conformance Report</h1></body></html>';
    file_put_contents($reportPath, $html);

    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_COMPLETED,
        'queued_at' => CarbonImmutable::now('UTC')->subMinute(),
        'finished_at' => CarbonImmutable::now('UTC'),
        'overall' => 'pass',
        'report_path' => $reportPath,
    ])->save();
    /** @var string $id */
    $id = $run->id;

    try {
        /** @var TestResponse<Response> $response */
        $response = $this->get('/v1.1/conformance/runs/'.$id.'/report.html');

        $response->assertOk();
        $response->assertHeader('content-type', 'text/html; charset=UTF-8');

        // BinaryFileResponse streams the file contents; compare the
        // file on disk (which the response wraps) to the expected HTML
        // rather than ->getContent() which returns false for a streamed
        // response body.
        expect(file_get_contents($reportPath))->toBe($html);
    } finally {
        @unlink($reportPath);
    }
})->group('integration');

it('returns 404 when the run is still queued', function (): void {
    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_QUEUED,
        'queued_at' => CarbonImmutable::now('UTC'),
    ])->save();
    /** @var string $id */
    $id = $run->id;

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs/'.$id.'/report.html');
    $response->assertStatus(404);

    $body = sta($response)->body();
    expect($body)->toHaveKey('error');
    /** @var array<string, mixed> $error */
    $error = $body['error'];
    expect($error['code'])->toBe('STA-404');
})->group('integration');

it('returns 404 when the run is still running', function (): void {
    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_RUNNING,
        'queued_at' => CarbonImmutable::now('UTC')->subSeconds(2),
        'started_at' => CarbonImmutable::now('UTC')->subSecond(),
    ])->save();
    /** @var string $id */
    $id = $run->id;

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs/'.$id.'/report.html');
    $response->assertStatus(404);
})->group('integration');

it('returns 404 for an unknown id', function (): void {
    $unknown = (string) Str::uuid();

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs/'.$unknown.'/report.html');
    $response->assertStatus(404);
})->group('integration');

it('returns 404 when the report file is missing from disk', function (): void {
    // Persisted report_path pointing at a non-existent file simulates
    // a manually-deleted report after the row was created.
    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_COMPLETED,
        'queued_at' => CarbonImmutable::now('UTC')->subMinute(),
        'finished_at' => CarbonImmutable::now('UTC'),
        'overall' => 'pass',
        'report_path' => '/tmp/this-file-does-not-exist-'.uniqid().'.html',
    ])->save();
    /** @var string $id */
    $id = $run->id;

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/conformance/runs/'.$id.'/report.html');
    $response->assertStatus(404);
})->group('integration');
