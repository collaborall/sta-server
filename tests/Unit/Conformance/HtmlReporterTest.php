<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\Conformance\AssertionResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\HtmlReporter;
use Collaborall\TestbedSensordataServer\Services\Conformance\ScenarioResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\Status;

/*
 * STA-013 — the HTML reporter is a pure string-emitter. We assert the
 * key sections are present, the scenario rows render their assertions,
 * and HTML escaping is applied to user-supplied messages.
 */

it('renders a complete HTML document with summary and per-scenario sections', function (): void {
    $reporter = new HtmlReporter;
    $now = new DateTimeImmutable('2026-05-20T12:00:00+00:00');
    $results = [
        new ScenarioResult(
            name: 'Smoke test',
            conformanceClass: 'Core / Sensing',
            status: Status::Pass,
            assertions: [new AssertionResult('GET /', Status::Pass, 'HTTP 200', '§ 9.2.1')],
        ),
    ];

    $html = $reporter->render($results, 'http://localhost:8000/v1.1/', null, $now);

    expect($html)->toContain('<!doctype html>');
    expect($html)->toContain('OGC SensorThings API');
    expect($html)->toContain('Smoke test');
    expect($html)->toContain('Core / Sensing');
    expect($html)->toContain('HTTP 200');
    expect($html)->toContain('bootstrap');
});

it('escapes assertion messages against HTML injection', function (): void {
    $reporter = new HtmlReporter;
    $results = [
        new ScenarioResult(
            name: 'Malicious',
            conformanceClass: 'Core / Sensing',
            status: Status::Fail,
            assertions: [new AssertionResult('xss', Status::Fail, '<script>alert(1)</script>')],
        ),
    ];

    $html = $reporter->render($results, 'http://localhost:8000/v1.1/', null, new DateTimeImmutable);

    expect($html)->toContain('&lt;script&gt;');
    expect($html)->not->toContain('<script>alert(1)</script>');
});

it('writes the report to the requested path', function (): void {
    $reporter = new HtmlReporter;
    $dir = sys_get_temp_dir().'/sta-conformance-'.uniqid();
    $path = $dir.'/run.html';

    try {
        $reporter->write([
            new ScenarioResult('S', 'Core / Sensing', Status::Pass, []),
        ], 'http://localhost:8000/v1.1/', null, new DateTimeImmutable, $path);

        expect(is_file($path))->toBeTrue();
        expect((string) file_get_contents($path))->toContain('OGC SensorThings');
    } finally {
        @unlink($path);
        @rmdir($dir);
    }
});

it('emits a oracle-diff details block when diff lines are recorded', function (): void {
    $reporter = new HtmlReporter;
    $results = [
        new ScenarioResult(
            name: 'WithOracle',
            conformanceClass: 'Core / Sensing',
            status: Status::Pass,
            assertions: [],
            oracleDiff: ['reference 200', 'STA 200'],
        ),
    ];

    $html = $reporter->render($results, 'http://localhost/v1.1/', 'http://localhost:18080/v1.1/', new DateTimeImmutable);

    expect($html)->toContain('oracle diff');
    expect($html)->toContain('reference 200');
});
