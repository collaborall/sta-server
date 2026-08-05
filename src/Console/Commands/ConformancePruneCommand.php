<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Console\Commands;

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\ConformanceRun;
use Illuminate\Console\Command;

/**
 * Retention sweep for the `conformance_runs` table.
 *
 * Implements §3.5 of `docs/management-api-spec.md` (STA-043, ADR-0018).
 * Deletes terminal-state runs (`completed`, `failed`) whose `finished_at`
 * is older than the configured threshold. Runs that are still queued or
 * running are preserved regardless of age — they have no `finished_at`
 * yet and the operator deals with hung jobs out of band.
 *
 * Wired into the host's Laravel scheduler from the service provider so
 * the prune happens daily once the host runs `php artisan schedule:work`.
 * The default retention of 30 days matches the testbed's
 * `~one-month-back` portal history expectation; override via the
 * `--days=` flag for ad-hoc deeper sweeps.
 *
 * Deleted-row count is printed so a cron capturing stdout has an audit
 * trail without parsing the runs table.
 */
final class ConformancePruneCommand extends Command
{
    /**
     * Default retention in days. The portal shows ~one month of history
     * at a time so 30 days is a sensible default; the host can pass
     * `--days=N` to override per invocation.
     */
    private const int DEFAULT_RETENTION_DAYS = 30;

    /** @var string */
    protected $signature = 'sta:conformance:prune
        {--days= : Retention in days (default: 30). Runs whose finished_at is older are deleted.}';

    /** @var string */
    protected $description = 'Delete terminal-state conformance_runs older than the retention threshold (default 30 days).';

    public function handle(): int
    {
        $days = $this->resolveDays();

        $threshold = CarbonImmutable::now('UTC')->subDays($days);

        $deletedRaw = ConformanceRun::query()
            ->whereIn('status', ConformanceRun::TERMINAL_STATUSES)
            ->whereNotNull('finished_at')
            ->where('finished_at', '<', $threshold)
            ->delete();

        // reason: Eloquent's Builder::delete() returns mixed at the
        // static-analysis layer (the Query Builder declares int while
        // the Eloquent Builder forwards it through a method that can
        // be overridden by SoftDeletingScope on other models). Cast
        // through a narrowing assertion so the interpolation below
        // stays statically clean at level max.
        $deleted = is_int($deletedRaw) ? $deletedRaw : 0;

        $this->components->info("Pruned {$deleted} conformance run(s) older than {$days} day(s).");

        return Command::SUCCESS;
    }

    private function resolveDays(): int
    {
        // reason: option() can return string|int|null depending on
        // how the caller dispatched the command (artisan() in tests
        // passes ints; CLI strings). Normalise to string first.
        $raw = $this->option('days');
        if ($raw === null) {
            return self::DEFAULT_RETENTION_DAYS;
        }
        $rawString = is_int($raw) ? (string) $raw : (is_string($raw) ? $raw : '');
        if ($rawString === '') {
            return self::DEFAULT_RETENTION_DAYS;
        }

        if (! ctype_digit($rawString)) {
            $this->components->warn("Invalid --days='{$rawString}', falling back to default ".self::DEFAULT_RETENTION_DAYS.'.');

            return self::DEFAULT_RETENTION_DAYS;
        }

        $value = (int) $rawString;
        if ($value < 1) {
            $this->components->warn('--days must be at least 1; falling back to default '.self::DEFAULT_RETENTION_DAYS.'.');

            return self::DEFAULT_RETENTION_DAYS;
        }

        return $value;
    }
}
