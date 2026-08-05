<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\Conformance\MatrixUpdater;
use Collaborall\TestbedSensordataServer\Services\Conformance\ScenarioResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\Status;

/*
 * STA-013 — MatrixUpdater rewrites only the Latest-run + Result cells of
 * known conformance-class rows. The update is idempotent — re-running
 * with the same input is a no-op.
 */

function fixtureMatrix(): string
{
    return <<<'MD'
# Header

| Conformance class | Required | Latest run | Result | Notes |
|---|---|---|---|---|
| Core / Sensing | yes | 2026-05-18 (manual) | pass | seed notes |
| Resource path | yes | 2026-05-18 (manual) | pass | nested-paths |
| Batch | no | — | — | Could-Have |

Trailing prose.
MD;
}

it('rewrites the Latest run + Result columns for known classes', function (): void {
    $tmp = tempnam(sys_get_temp_dir(), 'sta-matrix-');
    expect($tmp)->toBeString();
    file_put_contents($tmp, fixtureMatrix());

    try {
        $updater = new MatrixUpdater(new DateTimeImmutable('2026-05-20T00:00:00+00:00'));
        $changed = $updater->update($tmp, [
            new ScenarioResult('s', 'Core / Sensing', Status::Pass, []),
            new ScenarioResult('s', 'Resource path', Status::Fail, []),
        ]);

        expect($changed)->toBeTrue();
        $output = (string) file_get_contents($tmp);
        expect($output)->toContain('| Core / Sensing | yes | 2026-05-20 (sta:conformance) | pass | seed notes |');
        expect($output)->toContain('| Resource path | yes | 2026-05-20 (sta:conformance) | fail | nested-paths |');
        // Unrelated rows survive.
        expect($output)->toContain('| Batch | no | — | — | Could-Have |');
    } finally {
        @unlink($tmp);
    }
});

it('is idempotent on repeated runs', function (): void {
    $tmp = tempnam(sys_get_temp_dir(), 'sta-matrix-');
    expect($tmp)->toBeString();
    file_put_contents($tmp, fixtureMatrix());

    try {
        $updater = new MatrixUpdater(new DateTimeImmutable('2026-05-20T00:00:00+00:00'));
        $results = [new ScenarioResult('s', 'Core / Sensing', Status::Pass, [])];
        $first = $updater->update($tmp, $results);
        $second = $updater->update($tmp, $results);

        expect($first)->toBeTrue();
        expect($second)->toBeFalse();
    } finally {
        @unlink($tmp);
    }
});

it('throws when the matrix file is not writable', function (): void {
    $updater = new MatrixUpdater(new DateTimeImmutable);
    $updater->update('/no/such/path/OGC-COMPLIANCE.md', []);
})->throws(RuntimeException::class);

it('collapses multiple scenarios in the same conformance class to the worst status', function (): void {
    $tmp = tempnam(sys_get_temp_dir(), 'sta-matrix-');
    expect($tmp)->toBeString();
    file_put_contents($tmp, fixtureMatrix());

    try {
        $updater = new MatrixUpdater(new DateTimeImmutable('2026-05-20T00:00:00+00:00'));
        $updater->update($tmp, [
            new ScenarioResult('a', 'Core / Sensing', Status::Pass, []),
            new ScenarioResult('b', 'Core / Sensing', Status::Fail, []),
        ]);

        $output = (string) file_get_contents($tmp);
        expect($output)->toContain('| Core / Sensing | yes | 2026-05-20 (sta:conformance) | fail | seed notes |');
    } finally {
        @unlink($tmp);
    }
});
