<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance;

use DateTimeInterface;
use RuntimeException;

/**
 * Renders a single-file HTML report from a list of {@see ScenarioResult}.
 *
 * The report uses Bootstrap 5 via CDN so the file is portable (open it
 * locally, attach it to a tender deliverable, drop it on a static host
 * — all the same single document). No invented design system: the
 * tender scoring rewards content, not visuals (per the epic's risks
 * section).
 *
 * STA-013 — see docs/adr/0016-conformance-runner.md.
 */
final class HtmlReporter
{
    /**
     * @param list<ScenarioResult> $results
     */
    public function render(array $results, string $serverUrl, ?string $oracleUrl, DateTimeInterface $generatedAt): string
    {
        $rollup = ConformanceRunner::rollup($results);
        $summary = $this->summarise($results);

        $body = $this->renderHeader($serverUrl, $oracleUrl, $generatedAt, $rollup, $summary);
        foreach ($results as $result) {
            $body .= $this->renderScenario($result);
        }

        return $this->wrap($body, $generatedAt);
    }

    /**
     * @param list<ScenarioResult> $results
     */
    public function write(array $results, string $serverUrl, ?string $oracleUrl, DateTimeInterface $generatedAt, string $path): void
    {
        $dir = dirname($path);
        if (! is_dir($dir) && ! mkdir($dir, 0o755, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create directory {$dir}");
        }

        $html = $this->render($results, $serverUrl, $oracleUrl, $generatedAt);
        if (file_put_contents($path, $html) === false) {
            throw new RuntimeException("Unable to write report to {$path}");
        }
    }

    /**
     * @param list<ScenarioResult> $results
     * @return array{pass:int,partial:int,fail:int,skipped:int}
     */
    private function summarise(array $results): array
    {
        $counts = ['pass' => 0, 'partial' => 0, 'fail' => 0, 'skipped' => 0];
        foreach ($results as $result) {
            $counts[$result->status->value]++;
        }

        return $counts;
    }

    /**
     * @param array{pass:int,partial:int,fail:int,skipped:int} $summary
     */
    private function renderHeader(string $serverUrl, ?string $oracleUrl, DateTimeInterface $at, Status $rollup, array $summary): string
    {
        $badge = $this->badgeFor($rollup);
        $oracle = $oracleUrl === null ? '<em class="text-muted">not configured</em>' : $this->escape($oracleUrl);

        return '<header class="mb-4">'
            .'<h1 class="mb-3">OGC SensorThings API — Conformance run '.$badge.'</h1>'
            .'<table class="table table-sm w-auto">'
            .'<tbody>'
            .'<tr><th scope="row">Server under test</th><td><code>'.$this->escape($serverUrl).'</code></td></tr>'
            .'<tr><th scope="row">reference oracle</th><td>'.$oracle.'</td></tr>'
            .'<tr><th scope="row">Generated at</th><td>'.$this->escape($at->format(DATE_ATOM)).'</td></tr>'
            .'<tr><th scope="row">Scenarios</th><td>pass='.$summary['pass'].' · partial='.$summary['partial'].' · fail='.$summary['fail'].' · skipped='.$summary['skipped'].'</td></tr>'
            .'</tbody></table>'
            .'</header>';
    }

    private function renderScenario(ScenarioResult $result): string
    {
        $badge = $this->badgeFor($result->status);
        $rows = '';
        foreach ($result->assertions as $a) {
            $rowBadge = $this->badgeFor($a->status);
            $spec = $a->spec === null ? '' : '<small class="text-muted ms-2">'.$this->escape($a->spec).'</small>';
            $rows .= '<tr><td>'.$rowBadge.'</td><td>'.$this->escape($a->name).$spec.'</td><td><code>'.$this->escape($a->message).'</code></td></tr>';
        }

        $oracleBlock = '';
        if ($result->oracleDiff !== []) {
            $items = '';
            foreach ($result->oracleDiff as $line) {
                $items .= '<li><code>'.$this->escape($line).'</code></li>';
            }
            $oracleBlock = '<details class="mt-2"><summary>oracle diff</summary><ul class="mb-0">'.$items.'</ul></details>';
        }

        $notes = $result->notes === '' ? '' : '<p class="text-muted small mb-2">'.nl2br($this->escape($result->notes), false).'</p>';

        return '<section class="card mb-4">'
            .'<div class="card-header d-flex justify-content-between align-items-center">'
            .'<div><strong>'.$this->escape($result->name).'</strong>'
            .'<br><small class="text-muted">conformance class: '.$this->escape($result->conformanceClass).'</small></div>'
            .'<div>'.$badge.'</div>'
            .'</div>'
            .'<div class="card-body">'
            .$notes
            .'<table class="table table-sm table-striped mb-0"><thead><tr><th></th><th>Assertion</th><th>Detail</th></tr></thead><tbody>'
            .$rows
            .'</tbody></table>'
            .$oracleBlock
            .'</div></section>';
    }

    private function badgeFor(Status $status): string
    {
        $cls = match ($status) {
            Status::Pass => 'success',
            Status::Partial => 'warning text-dark',
            Status::Fail => 'danger',
            Status::Skipped => 'secondary',
        };

        return '<span class="badge bg-'.$cls.'">'.$this->escape($status->value).'</span>';
    }

    private function wrap(string $body, DateTimeInterface $at): string
    {
        $title = 'STA Conformance — '.$at->format('Y-m-d H:i');

        return '<!doctype html>'
            ."\n".'<html lang="en"><head><meta charset="utf-8">'
            .'<title>'.$this->escape($title).'</title>'
            .'<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">'
            .'</head><body><main class="container py-4">'
            .$body
            .'<footer class="text-muted small mt-5">Generated by <code>sta:conformance</code> — STA-013. Bootstrap loaded via CDN.</footer>'
            .'</main></body></html>'."\n";
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
