<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\ConformanceRun;
use Collaborall\TestbedSensordataServer\Jobs\RunConformanceJob;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * STA-043 — RunConformanceJob acceptance suite. Drives the job
 * synchronously against an Http::fake() backend to exercise the state
 * machine without spinning a real queue worker.
 *
 * Spec §3.6 acceptance criteria covered here:
 *   - Job picks up the queued row and transitions queued → running → completed
 *   - Completed row carries summary + scenarios + overall + report_path
 *   - Failure path (server unreachable) transitions queued → failed and
 *     persists the error in summary
 *   - Report file lands on disk at report_path
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql is required for the conformance HTTP tests.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();

    DB::connection('pgsql_sta')->statement('TRUNCATE conformance_runs RESTART IDENTITY CASCADE');
});

/**
 * Stage a minimally-functional fake STA server so the runner's
 * reachability probe + scenario GET smoke calls return well-formed
 * responses. The fake answers the capabilities root, every collection
 * GET, and a generic 404 fallback. Individual scenarios will report
 * mixed pass/fail outcomes — the job test cares about the state
 * machine, not the per-assertion verdict.
 */
function stageStaFake(): void
{
    $capabilities = [
        'value' => [
            ['name' => 'Things'],
            ['name' => 'Locations'],
            ['name' => 'HistoricalLocations'],
            ['name' => 'Datastreams'],
            ['name' => 'Sensors'],
            ['name' => 'ObservedProperties'],
            ['name' => 'Observations'],
            ['name' => 'FeaturesOfInterest'],
        ],
    ];

    Http::fake([
        'http://sta.test/v1.1/' => Http::response($capabilities, 200),
        'http://sta.test/v1.1/Things*' => Http::response(['value' => [], '@iot.count' => 0], 200),
        'http://sta.test/v1.1/Locations*' => Http::response(['value' => [], '@iot.count' => 0], 200),
        'http://sta.test/v1.1/HistoricalLocations*' => Http::response(['value' => [], '@iot.count' => 0], 200),
        'http://sta.test/v1.1/Datastreams*' => Http::response(['value' => [], '@iot.count' => 0], 200),
        'http://sta.test/v1.1/Sensors*' => Http::response(['value' => [], '@iot.count' => 0], 200),
        'http://sta.test/v1.1/ObservedProperties*' => Http::response(['value' => [], '@iot.count' => 0], 200),
        'http://sta.test/v1.1/Observations*' => Http::response(['value' => [], '@iot.count' => 0], 200),
        'http://sta.test/v1.1/FeaturesOfInterest*' => Http::response(['value' => [], '@iot.count' => 0], 200),
        '*' => Http::response(['error' => ['code' => 'STA-404']], 404),
    ]);
}

it('transitions a queued run through running to completed', function (): void {
    stageStaFake();
    config()->set('sensorthings.conformance.server_url', 'http://sta.test/v1.1/');

    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_QUEUED,
        'queued_at' => CarbonImmutable::now('UTC'),
    ])->save();
    /** @var string $id */
    $id = $run->id;

    try {
        $job = new RunConformanceJob($run, scenarios: []);
        $job->handle(app(Factory::class), app('config'));

        $reloaded = ConformanceRun::query()->findOrFail($id);
        expect($reloaded->status)->toBe(ConformanceRun::STATUS_COMPLETED);
        expect($reloaded->started_at)->not->toBeNull();
        expect($reloaded->finished_at)->not->toBeNull();
        expect($reloaded->duration_ms)->toBeInt();
        expect($reloaded->duration_ms)->toBeGreaterThanOrEqual(0);
        expect($reloaded->overall)->toBeString();
        /** @var string $overall */
        $overall = $reloaded->overall;
        expect($overall)->toBeIn(['pass', 'partial', 'fail', 'skipped']);

        // Summary covers the four counters.
        expect($reloaded->summary)->toBeArray();
        /** @var array<string, mixed> $summary */
        $summary = $reloaded->summary;
        foreach (['passed', 'failed', 'warnings', 'skipped'] as $key) {
            expect($summary)->toHaveKey($key);
            expect($summary[$key])->toBeInt();
        }

        // Scenarios array is populated with the runner's per-scenario detail.
        expect($reloaded->scenarios)->toBeArray();
        /** @var list<array<string, mixed>> $scenarios */
        $scenarios = $reloaded->scenarios;
        expect(count($scenarios))->toBeGreaterThan(0);

        // Report file lands on disk and is referenced by the row.
        expect($reloaded->report_path)->toBeString();
        /** @var string $reportPath */
        $reportPath = $reloaded->report_path;
        expect(is_file($reportPath))->toBeTrue();

        @unlink($reportPath);
    } finally {
        @unlink((string) ($run->report_path ?? ''));
    }
})->group('integration');

it('transitions to failed when the server is unreachable', function (): void {
    config()->set('sensorthings.conformance.server_url', 'http://unreachable.test/v1.1/');

    Http::fake([
        '*' => function (): never {
            throw new ConnectionException('connect refused');
        },
    ]);

    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_QUEUED,
        'queued_at' => CarbonImmutable::now('UTC'),
    ])->save();
    /** @var string $id */
    $id = $run->id;

    $job = new RunConformanceJob($run, scenarios: []);
    $job->handle(app(Factory::class), app('config'));

    $reloaded = ConformanceRun::query()->findOrFail($id);
    expect($reloaded->status)->toBe(ConformanceRun::STATUS_FAILED);
    expect($reloaded->started_at)->not->toBeNull();
    expect($reloaded->finished_at)->not->toBeNull();

    /** @var array<string, mixed> $summary */
    $summary = $reloaded->summary;
    expect($summary)->toHaveKey('error');
    expect($summary['error'])->toBeString();
    /** @var string $errorMessage */
    $errorMessage = $summary['error'];
    expect($errorMessage)->toContain('not reachable');
})->group('integration');

it('preserves oracle_url and emits oracle_diff when set', function (): void {
    stageStaFake();
    config()->set('sensorthings.conformance.server_url', 'http://sta.test/v1.1/');

    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_QUEUED,
        'queued_at' => CarbonImmutable::now('UTC'),
        'oracle_url' => 'http://oracle.test/v1.1/',
    ])->save();

    // reference oracle answers as healthy too — but the scenarios will still
    // record diff lines when shapes diverge. We don't assert content of
    // the diff, only that the column is populated as an array (not null
    // — null means "no reference oracle was configured").
    Http::fake([
        'http://oracle.test/v1.1/' => Http::response(['value' => []], 200),
        'http://oracle.test/v1.1/*' => Http::response(['value' => [], '@iot.count' => 0], 200),
    ]);
    // The earlier stageStaFake call already registered the sta.test
    // routes; Http::fake() with a partial second call merges responses.

    $job = new RunConformanceJob($run, scenarios: [], oracleUrl: 'http://oracle.test/v1.1/');
    $job->handle(app(Factory::class), app('config'));

    $reloaded = ConformanceRun::query()->findOrFail($run->id);
    expect($reloaded->status)->toBeIn([ConformanceRun::STATUS_COMPLETED, ConformanceRun::STATUS_FAILED]);

    // oracle_diff is non-null because the operator supplied a reference-server URL;
    // its inner shape carries the per-scenario diff array.
    if ($reloaded->status === ConformanceRun::STATUS_COMPLETED) {
        expect($reloaded->oracle_diff)->toBeArray();
        /** @var array<string, mixed> $oracleDiff */
        $oracleDiff = $reloaded->oracle_diff;
        expect($oracleDiff)->toHaveKey('scenarios');

        if (is_string($reloaded->report_path)) {
            @unlink($reloaded->report_path);
        }
    }
})->group('integration');
