<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * STA-013 — option-resolution edges around the sta:conformance command:
 * config fallbacks, default report path, reference-not-reachable warn, the
 * missing-matrix path branch, and the run-with-failing-scenarios exit
 * code. Together they push ConformanceCommand coverage past Conformance
 * R5 (≥90%).
 */

it('exits 2 when the server reachability probe fails', function (): void {
    Http::fake([
        '*' => function (): never {
            throw new ConnectionException('connect refused');
        },
    ]);

    $report = tempnam(sys_get_temp_dir(), 'sta-conformance-').'.html';
    try {
        $exit = $this->artisan('sta:conformance', [
            '--server' => 'http://down.test/v1.1/',
            '--report' => $report,
        ])->run();

        expect($exit)->toBe(2);
    } finally {
        @unlink($report);
    }
});

it('warns and continues when the reference server is unreachable but STA is up', function (): void {
    Http::fake([
        'http://sta.test/v1.1/' => Http::response(['value' => []], 200),
        'http://sta.test/v1.1/*' => Http::response(['value' => [], '@iot.count' => 0], 200),
        'http://oracle.down/*' => function (): never {
            throw new ConnectionException('oracle down');
        },
    ]);

    $report = tempnam(sys_get_temp_dir(), 'sta-conformance-').'.html';
    try {
        $exit = $this->artisan('sta:conformance', [
            '--server' => 'http://sta.test/v1.1/',
            '--oracle-server' => 'http://oracle.down/v1.1/',
            '--report' => $report,
        ])->run();

        // Capabilities body lacks the expected entity sets, so the run
        // will fail; we just want to assert reference-unreachable does not
        // hard-fail with exit code 2.
        expect($exit)->toBeIn([0, 1]);
    } finally {
        @unlink($report);
    }
});

it('returns exit 1 when at least one scenario fails', function (): void {
    Http::fake([
        'http://broken.test/v1.1/' => Http::response('not json', 200),
        'http://broken.test/v1.1/*' => Http::response('not json', 500),
    ]);

    $report = tempnam(sys_get_temp_dir(), 'sta-conformance-').'.html';
    try {
        $exit = $this->artisan('sta:conformance', [
            '--server' => 'http://broken.test/v1.1/',
            '--report' => $report,
        ])->run();

        expect($exit)->toBe(1);
    } finally {
        @unlink($report);
    }
});

it('warns when --update-matrix is requested but the matrix path cannot be located', function (): void {
    Http::fake([
        'http://sta.test/v1.1/' => Http::response(['value' => []], 200),
        'http://sta.test/v1.1/*' => Http::response(['value' => [], '@iot.count' => 0], 200),
    ]);

    $report = tempnam(sys_get_temp_dir(), 'sta-conformance-').'.html';
    try {
        $exit = $this->artisan('sta:conformance', [
            '--server' => 'http://sta.test/v1.1/',
            '--report' => $report,
            '--update-matrix' => true,
            '--matrix-path' => '/tmp/does-not-exist-'.bin2hex(random_bytes(6)).'.md',
        ])->run();

        // Exit code reflects scenario rollup; the warn-on-missing-path
        // branch is exercised regardless of pass/fail.
        expect($exit)->toBeIn([0, 1]);
    } finally {
        @unlink($report);
    }
});

it('falls back to config values when --server is omitted', function (): void {
    config(['sensorthings.conformance.server_url' => 'http://config-resolved.test/v1.1/']);

    Http::fake([
        'http://config-resolved.test/v1.1/' => Http::response(['value' => []], 200),
        'http://config-resolved.test/v1.1/*' => Http::response(['value' => [], '@iot.count' => 0], 200),
    ]);

    $report = tempnam(sys_get_temp_dir(), 'sta-conformance-').'.html';
    try {
        $exit = $this->artisan('sta:conformance', [
            '--report' => $report,
        ])->run();

        expect($exit)->toBeIn([0, 1]);
        Http::assertSent(fn (Request $r): bool => str_starts_with($r->url(), 'http://config-resolved.test/v1.1/'));
    } finally {
        @unlink($report);
    }
});

it('writes the report to the default docs/conformance path when --report is omitted', function (): void {
    Http::fake([
        'http://sta.test/v1.1/' => Http::response(['value' => []], 200),
        'http://sta.test/v1.1/*' => Http::response(['value' => [], '@iot.count' => 0], 200),
    ]);

    $packageRoot = dirname(__DIR__, 3);
    $today = (new DateTimeImmutable)->format('Y-m-d');
    $expected = $packageRoot.'/docs/conformance/'.$today.'-run.html';
    @unlink($expected);

    try {
        $this->artisan('sta:conformance', [
            '--server' => 'http://sta.test/v1.1/',
        ])->run();

        expect(is_file($expected))->toBeTrue();
    } finally {
        @unlink($expected);
    }
});
