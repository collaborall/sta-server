<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance;

use DateTimeInterface;
use RuntimeException;

/**
 * Idempotent updater for the "Conformance matrix — testbed targets" table
 * in `OGC-COMPLIANCE.md` (resolved by the calling command).
 *
 * The updater locates rows by their leftmost cell (conformance class
 * name) and rewrites the `Latest run` + `Result` columns only. Rows for
 * conformance classes the runner does not own (e.g. `Batch`, `MQTT
 * extension`) are left untouched, so the table can carry classes the
 * runner has not implemented yet without round-trip churn.
 *
 * Calling {@see update()} repeatedly with the same input is a no-op —
 * the regex match + targeted column replacement guarantees idempotence.
 *
 * STA-013 — see docs/adr/0016-conformance-runner.md.
 */
final readonly class MatrixUpdater
{
    public function __construct(private DateTimeInterface $generatedAt) {}

    /**
     * @param list<ScenarioResult> $results
     */
    public function update(string $matrixPath, array $results): bool
    {
        if (! is_file($matrixPath) || ! is_readable($matrixPath) || ! is_writable($matrixPath)) {
            throw new RuntimeException("OGC-COMPLIANCE.md not writable at {$matrixPath}");
        }
        $original = file_get_contents($matrixPath);
        if ($original === false) {
            throw new RuntimeException("Unable to read {$matrixPath}");
        }

        $byClass = $this->collapseByClass($results);
        $updated = $this->applyUpdates($original, $byClass);

        if ($updated === $original) {
            return false;
        }

        if (file_put_contents($matrixPath, $updated) === false) {
            throw new RuntimeException("Unable to write {$matrixPath}");
        }

        return true;
    }

    /**
     * @param list<ScenarioResult> $results
     * @return array<string,Status>
     */
    private function collapseByClass(array $results): array
    {
        $byClass = [];
        foreach ($results as $result) {
            $current = $byClass[$result->conformanceClass] ?? Status::Pass;
            $byClass[$result->conformanceClass] = $result->status->worseThan($current) ? $result->status : $current;
        }

        return $byClass;
    }

    /**
     * @param array<string,Status> $byClass
     */
    private function applyUpdates(string $markdown, array $byClass): string
    {
        $date = $this->generatedAt->format('Y-m-d');
        foreach ($byClass as $class => $status) {
            $markdown = $this->rewriteRow($markdown, $class, $date, $status);
        }

        return $markdown;
    }

    private function rewriteRow(string $markdown, string $className, string $date, Status $status): string
    {
        $escaped = preg_quote($className, '/');
        // reason: the table rows take the form
        //   | <class> | <required> | <latest run> | <result> | <notes> |
        // we rewrite columns 3 + 4 only. The (?P<…>) named groups make
        // the substitution readable without touching the notes cell —
        // which is hand-curated.
        $pattern = '/^(\|\s*'.$escaped.'\s*\|\s*[^|]+\|)\s*[^|]*\|\s*[^|]*\|(\s*[^|]*\|)\s*$/m';
        $replacement = '$1 '.$date.' (sta:conformance) | '.$status->value.' |$2';

        return preg_replace($pattern, $replacement, $markdown) ?? $markdown;
    }
}
