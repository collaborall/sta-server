<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Console\Commands;

use Collaborall\TestbedSensordataServer\Services\Conformance\ConformanceRunner;
use Collaborall\TestbedSensordataServer\Services\Conformance\HtmlReporter;
use Collaborall\TestbedSensordataServer\Services\Conformance\MatrixUpdater;
use Collaborall\TestbedSensordataServer\Services\Conformance\ScenarioResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Collaborall\TestbedSensordataServer\Services\Conformance\Status;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Factory as HttpFactory;
use RuntimeException;

/**
 * OGC SensorThings API conformance test runner — `sta:conformance`.
 *
 * Implements QUALITY-GATES.md Gate 3 (Issue #3 in the gate definition).
 * Replaces the manual oracle-diff workflow that the early conformance
 * tickets ran by hand — see the "oracle runtime diff" sections in
 * `OGC-COMPLIANCE.md`.
 *
 * The command does not boot the local server itself; the operator runs
 * `php artisan serve` (or hits a deployed instance) and points the
 * runner at it via `--server=`. This keeps the command portable across
 * environments where docker port-forwarding, Sail, and bare-metal
 * Laravel all coexist — the runner is implementation-agnostic, which
 * also means we can validate other STA implementations with the same
 * tool (tender-scoring nice-to-have).
 *
 * Exit codes:
 *
 *   0 — every scenario passed (or `partial` — documented deviations only)
 *   1 — at least one scenario failed
 *   2 — unrecoverable error (server unreachable, report write failure)
 *
 * STA-013 — see docs/adr/0016-conformance-runner.md.
 */
final class ConformanceCommand extends Command
{
    /** @var string */
    protected $signature = 'sta:conformance
        {--entities= : Comma-separated entity sets to test (default: all)}
        {--report= : Output path for the HTML report (default: docs/conformance/<date>-run.html)}
        {--server= : STA server base URL under test (default: http://localhost:8000/v1.1/)}
        {--token= : Bearer token for a gated deployment (sent as Authorization: Bearer)}
        {--oracle-server= : Optional reference-server base URL for runtime diff (default: none)}
        {--update-matrix : Rewrite the conformance matrix in OGC-COMPLIANCE.md}
        {--matrix-path= : Override OGC-COMPLIANCE.md location (default: auto-discovered)}';

    /** @var string */
    protected $description = 'Run the OGC SensorThings API conformance scenarios against a live server (Quality Gate 3).';

    public function handle(HttpFactory $http): int
    {
        $serverUrl = $this->resolveServerUrl();
        $oracleUrl = $this->resolveOracleUrl();
        $token = $this->resolveToken();

        $sta = new StaClient($http, $serverUrl, token: $token);
        if (! $sta->reachable()) {
            $this->components->error("STA server not reachable at {$serverUrl}. Start it with `php artisan serve` (or pass --server=).");

            return 2;
        }

        $oracle = null;
        if ($oracleUrl !== null) {
            $oracle = new StaClient($http, $oracleUrl);
            if (! $oracle->reachable()) {
                $this->components->warn("Reference server not reachable at {$oracleUrl} — diff sections will be skipped.");
                $oracle = null;
            }
        }

        $entities = $this->parseEntities();
        $runner = ConformanceRunner::defaults($sta, $oracle, $entities);

        $this->components->info(sprintf('Running %d conformance scenarios against %s', count($runner->scenarios()), $serverUrl));

        $results = $runner->run();
        $this->renderConsoleSummary($results);

        $now = new DateTimeImmutable;
        $reportPath = $this->resolveReportPath($now);
        try {
            (new HtmlReporter)->write($results, $serverUrl, $oracleUrl, $now, $reportPath);
            $this->components->info("HTML report written to {$reportPath}");
        } catch (RuntimeException $e) {
            $this->components->error('Unable to write report: '.$e->getMessage());

            return 2;
        }

        if ($this->option('update-matrix') === true) {
            $matrixPath = $this->resolveMatrixPath();
            if ($matrixPath !== null) {
                $changed = new MatrixUpdater($now)->update($matrixPath, $results);
                $this->components->info($changed ? "Matrix updated at {$matrixPath}" : 'Matrix already up to date.');
            } else {
                $this->components->warn('--update-matrix requested but OGC-COMPLIANCE.md could not be located. Pass --matrix-path=.');
            }
        }

        $rollup = ConformanceRunner::rollup($results);

        return $rollup === Status::Fail ? 1 : 0;
    }

    /**
     * @param list<ScenarioResult> $results
     */
    private function renderConsoleSummary(array $results): void
    {
        foreach ($results as $result) {
            $label = match ($result->status) {
                Status::Pass => '<fg=green>pass</>',
                Status::Partial => '<fg=yellow>partial</>',
                Status::Fail => '<fg=red>FAIL</>',
                Status::Skipped => '<fg=blue>skip</>',
            };
            $this->line(sprintf(
                ' %s  %s — %d/%d assertions',
                $label,
                $result->name,
                $result->passedCount(),
                $result->totalCount(),
            ));
            foreach ($result->assertions as $a) {
                if ($a->status === Status::Fail) {
                    $this->line('    <fg=red>·</> '.$a->name.': '.$a->message);
                }
            }
        }
    }

    private function resolveServerUrl(): string
    {
        $option = $this->option('server');
        if (is_string($option) && $option !== '') {
            return $option;
        }
        $config = config('sensorthings.conformance.server_url', 'http://localhost:8000/v1.1/');

        return is_string($config) && $config !== '' ? $config : 'http://localhost:8000/v1.1/';
    }

    private function resolveToken(): ?string
    {
        $option = $this->option('token');
        if (is_string($option) && $option !== '') {
            return $option;
        }

        $config = config('sensorthings.conformance.token');

        return is_string($config) && $config !== '' ? $config : null;
    }

    private function resolveOracleUrl(): ?string
    {
        $option = $this->option('oracle-server');
        if (is_string($option) && $option !== '') {
            return $option;
        }
        $config = config('sensorthings.conformance.oracle_url');

        return is_string($config) && $config !== '' ? $config : null;
    }

    /**
     * @return list<string>
     */
    private function parseEntities(): array
    {
        $raw = $this->option('entities');
        if (! is_string($raw) || $raw === '') {
            return [];
        }
        $parts = array_filter(array_map(trim(...), explode(',', $raw)), static fn (string $s): bool => $s !== '');

        return array_values($parts);
    }

    private function resolveReportPath(DateTimeInterface $at): string
    {
        $option = $this->option('report');
        if (is_string($option) && $option !== '') {
            return $option;
        }

        return dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'conformance'.DIRECTORY_SEPARATOR.$at->format('Y-m-d').'-run.html';
    }

    private function resolveMatrixPath(): ?string
    {
        $option = $this->option('matrix-path');
        if (is_string($option) && $option !== '') {
            return is_file($option) ? $option : null;
        }

        // reason: the matrix usually lives at the repo root, but downstream
        // integrators may keep it one or two levels above the package
        // checkout. Walk a few well-known relative paths so the command
        // works without explicit `--matrix-path=` configuration; callers
        // who keep the matrix elsewhere can always pass the option.
        $candidates = [
            dirname(__DIR__, 3).'/OGC-COMPLIANCE.md',
            dirname(__DIR__, 3).'/../OGC-COMPLIANCE.md',
            dirname(__DIR__, 3).'/../../OGC-COMPLIANCE.md',
        ];
        foreach ($candidates as $candidate) {
            $resolved = realpath($candidate);
            if ($resolved !== false) {
                return $resolved;
            }
        }

        return null;
    }
}
