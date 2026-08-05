<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\ConformanceRun;
use Illuminate\Support\Facades\DB;

/*
 * STA-043 — sta:conformance:prune acceptance suite.
 *
 * Spec §3.6 acceptance criteria covered here:
 *   - sta:conformance:prune removes rows older than the threshold (default 30 days)
 *   - rows in non-terminal states (queued/running) are preserved regardless of age
 *   - --days= overrides the default retention
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql is required for the conformance HTTP tests.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();

    DB::connection('pgsql_sta')->statement('TRUNCATE conformance_runs RESTART IDENTITY CASCADE');
});

/**
 * Persist a terminal-state run with explicit timestamps. We use
 * `forceFill` + `save` rather than the model's `creating` hook so we
 * can pin `finished_at` to a specific point in the past — Eloquent's
 * mass-assignment guards normally block that.
 */
function seedTerminalRun(string $status, CarbonImmutable $finishedAt): string
{
    $run = new ConformanceRun;
    $run->forceFill([
        'status' => $status,
        'queued_at' => $finishedAt->subMinute(),
        'started_at' => $finishedAt->subMinute(),
        'finished_at' => $finishedAt,
        'overall' => 'pass',
        'duration_ms' => 60_000,
        'summary' => ['passed' => 9, 'failed' => 0, 'warnings' => 0, 'skipped' => 0],
    ])->save();

    /** @var string $id */
    $id = $run->id;

    return $id;
}

it('removes completed runs older than 30 days by default', function (): void {
    $old = seedTerminalRun(ConformanceRun::STATUS_COMPLETED, CarbonImmutable::now('UTC')->subDays(45));
    $young = seedTerminalRun(ConformanceRun::STATUS_COMPLETED, CarbonImmutable::now('UTC')->subDays(5));

    $exit = $this->artisan('sta:conformance:prune')->run();
    expect($exit)->toBe(0);

    expect(ConformanceRun::query()->find($old))->toBeNull();
    expect(ConformanceRun::query()->find($young))->not->toBeNull();
})->group('integration');

it('removes failed runs older than the threshold', function (): void {
    $old = seedTerminalRun(ConformanceRun::STATUS_FAILED, CarbonImmutable::now('UTC')->subDays(60));

    $exit = $this->artisan('sta:conformance:prune')->run();
    expect($exit)->toBe(0);

    expect(ConformanceRun::query()->find($old))->toBeNull();
})->group('integration');

it('preserves queued runs regardless of queued_at age', function (): void {
    // A queued run from 90 days ago is unusual (the queue has been
    // hung that long) but the prune should not delete it — there is
    // no finished_at and the operator deals with hung jobs out of band.
    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_QUEUED,
        'queued_at' => CarbonImmutable::now('UTC')->subDays(90),
    ])->save();
    /** @var string $id */
    $id = $run->id;

    $exit = $this->artisan('sta:conformance:prune')->run();
    expect($exit)->toBe(0);

    expect(ConformanceRun::query()->find($id))->not->toBeNull();
})->group('integration');

it('preserves running runs regardless of started_at age', function (): void {
    $run = new ConformanceRun;
    $run->forceFill([
        'status' => ConformanceRun::STATUS_RUNNING,
        'queued_at' => CarbonImmutable::now('UTC')->subDays(90),
        'started_at' => CarbonImmutable::now('UTC')->subDays(89),
    ])->save();
    /** @var string $id */
    $id = $run->id;

    $exit = $this->artisan('sta:conformance:prune')->run();
    expect($exit)->toBe(0);

    expect(ConformanceRun::query()->find($id))->not->toBeNull();
})->group('integration');

it('honours --days= to override the default retention', function (): void {
    $sevenDays = seedTerminalRun(ConformanceRun::STATUS_COMPLETED, CarbonImmutable::now('UTC')->subDays(7));

    // Default keeps 30 days, so the 7-day-old row survives a regular sweep.
    $this->artisan('sta:conformance:prune')->run();
    expect(ConformanceRun::query()->find($sevenDays))->not->toBeNull();

    // --days=3 makes the same row eligible for deletion. Pass as a
    // string so the option matches the CLI shape (`--days=3` on the
    // shell arrives at the command as a string).
    $exit = $this->artisan('sta:conformance:prune', ['--days' => '3'])->run();
    expect($exit)->toBe(0);
    expect(ConformanceRun::query()->find($sevenDays))->toBeNull();
})->group('integration');

it('falls back to default when --days is non-numeric', function (): void {
    $old = seedTerminalRun(ConformanceRun::STATUS_COMPLETED, CarbonImmutable::now('UTC')->subDays(45));

    $exit = $this->artisan('sta:conformance:prune', ['--days' => 'abc'])->run();
    expect($exit)->toBe(0);

    // Default 30-day cutoff still deletes the 45-day-old row.
    expect(ConformanceRun::query()->find($old))->toBeNull();
})->group('integration');
