<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Jobs;

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\ConformanceRun;
use Collaborall\TestbedSensordataServer\Services\Conformance\ConformanceRunner;
use Collaborall\TestbedSensordataServer\Services\Conformance\HtmlReporter;
use Collaborall\TestbedSensordataServer\Services\Conformance\ScenarioResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Collaborall\TestbedSensordataServer\Services\Conformance\Status;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;
use Throwable;

/**
 * Drives one queued conformance run end-to-end.
 *
 * Wraps the ADR-0016 {@see ConformanceRunner} inside the Laravel queue
 * pipeline so `POST /v1.1/conformance/runs` does not block on the
 * full 30s+ scenario sweep. Implements the run-execution leg of §3.5 of
 * `docs/management-api-spec.md` (STA-043, ADR-0018).
 *
 * State machine matches §3.3:
 *   queued    — set by the controller on dispatch
 *   running   — set here on first attempt, with started_at
 *   completed — terminal: summary, scenarios, overall, report_path populated
 *   failed    — terminal: summary carries the error message
 *
 * The job is non-retrying by default: a failed run records the failure
 * and stops. Operators investigate via the persisted error and either
 * re-trigger a new run from the portal or run the CLI command for
 * deeper debugging.
 */
final class RunConformanceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Bounded wall-clock budget for one run. The CLI invocation hovers
     * in the tens of seconds; 300s is generous headroom for slower
     * environments without letting a runaway job pin the worker.
     */
    public int $timeout = 300;

    /**
     * No retries — failed runs are recorded and the operator decides
     * whether to dispatch a new one. Auto-retries would mask the
     * underlying environmental cause and double-bill the test target.
     */
    public int $tries = 1;

    /**
     * @param list<string> $scenarios entity-set or scenario filter — empty list ⇒ all
     */
    public function __construct(
        public readonly ConformanceRun $run,
        public readonly array $scenarios = [],
        public readonly ?string $oracleUrl = null,
    ) {
        $this->onQueue('sta-conformance');
    }

    public function handle(HttpFactory $http, Config $config): void
    {
        // Refresh in case the row was mutated between dispatch and
        // pickup (a stale `queued` state from a previous attempt, for
        // instance). The model-binding serializer reloads by PK, but
        // an explicit refresh inside the worker keeps the assertion
        // explicit.
        $this->run->refresh();

        $serverUrl = $this->resolveServerUrl($config);

        $sta = new StaClient($http, $serverUrl);
        $oracle = $this->oracleUrl !== null && $this->oracleUrl !== ''
            ? new StaClient($http, $this->oracleUrl)
            : null;

        $startedAt = CarbonImmutable::now('UTC');
        $start = microtime(true);

        $this->run->forceFill([
            'status' => ConformanceRun::STATUS_RUNNING,
            'started_at' => $startedAt,
        ])->save();

        try {
            if (! $sta->reachable()) {
                throw new RuntimeException("STA server under test is not reachable at {$serverUrl}.");
            }

            $runner = ConformanceRunner::defaults($sta, $oracle, $this->scenarios);
            $results = $runner->run();

            $overall = ConformanceRunner::rollup($results);

            $reportPath = $this->writeReport($results, $serverUrl, $startedAt);

            $durationMs = (int) ((microtime(true) - $start) * 1000);
            $finishedAt = CarbonImmutable::now('UTC');

            $this->run->forceFill([
                'status' => ConformanceRun::STATUS_COMPLETED,
                'finished_at' => $finishedAt,
                'duration_ms' => $durationMs,
                'overall' => $overall->value,
                'summary' => $this->summarise($results),
                'scenarios' => array_map(static fn (ScenarioResult $r): array => $r->toArray(), $results),
                'oracle_diff' => $this->oracleDiff($results),
                'report_path' => $reportPath,
            ])->save();
        } catch (Throwable $e) {
            $this->markFailed($e, $startedAt, $start);

            // reason: re-throwing would trigger Laravel's `failed()`
            // handler + a "1/1 attempts" log line. We've already
            // recorded the failure in the row; rethrowing only adds
            // noise for the host operator and would surface as a
            // queue-job failure rather than a portal-visible run
            // failure. The portal is the authoritative view.
        }
    }

    /**
     * Resolve the URL of the STA server the scenarios run against.
     * The default points at the same host the job is running on
     * (port 8000 / php artisan serve) because the most common
     * deployment is "run the conformance suite against the same
     * server we're hosting from" — the portal dispatches to a
     * specific instance.
     */
    private function resolveServerUrl(Config $config): string
    {
        $value = $config->get('sensorthings.conformance.server_url', 'http://localhost:8000/v1.1/');

        return is_string($value) && $value !== '' ? $value : 'http://localhost:8000/v1.1/';
    }

    /**
     * Persist the HTML report alongside the CLI runner's output dir so
     * the file can be served via `GET .../report.html`. Returns the
     * absolute path stored on the run row.
     *
     * @param list<ScenarioResult> $results
     */
    private function writeReport(array $results, string $serverUrl, CarbonImmutable $startedAt): string
    {
        $reportDir = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'conformance';
        $filename = $startedAt->format('Y-m-d').'-http-'.$this->run->id.'.html';
        $path = $reportDir.DIRECTORY_SEPARATOR.$filename;

        new HtmlReporter()->write($results, $serverUrl, $this->oracleUrl, $startedAt, $path);

        return $path;
    }

    /**
     * Roll up the scenario list into the summary block exposed via
     * `GET /v1.1/conformance/runs/{id}`. Counts match `summary` field
     * shape in spec §3.3.
     *
     * @param list<ScenarioResult> $results
     * @return array{passed: int, failed: int, warnings: int, skipped: int}
     */
    private function summarise(array $results): array
    {
        $counts = ['passed' => 0, 'failed' => 0, 'warnings' => 0, 'skipped' => 0];
        foreach ($results as $result) {
            match ($result->status) {
                Status::Pass => $counts['passed']++,
                Status::Fail => $counts['failed']++,
                Status::Partial => $counts['warnings']++,
                Status::Skipped => $counts['skipped']++,
            };
        }

        return $counts;
    }

    /**
     * Aggregate oracle-diff lines across scenarios into the row's
     * `oracle_diff` JSONB column. Returns `null` when no reference oracle
     * was configured — keeps the column unambiguous (absence = "no
     * second-impl comparison ran").
     *
     * @param list<ScenarioResult> $results
     * @return array{scenarios: array<string, list<string>>}|null
     */
    private function oracleDiff(array $results): ?array
    {
        if ($this->oracleUrl === null || $this->oracleUrl === '') {
            return null;
        }

        $byScenario = [];
        foreach ($results as $result) {
            if ($result->oracleDiff !== []) {
                $byScenario[$result->name] = $result->oracleDiff;
            }
        }

        return ['scenarios' => $byScenario];
    }

    private function markFailed(Throwable $e, CarbonImmutable $startedAt, float $start): void
    {
        $durationMs = (int) ((microtime(true) - $start) * 1000);

        $this->run->forceFill([
            'status' => ConformanceRun::STATUS_FAILED,
            'started_at' => $startedAt,
            'finished_at' => CarbonImmutable::now('UTC'),
            'duration_ms' => $durationMs,
            'summary' => [
                'error' => $e->getMessage(),
                'class' => $e::class,
            ],
        ])->save();
    }
}
