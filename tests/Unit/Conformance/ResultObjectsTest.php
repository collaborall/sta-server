<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\Conformance\AssertionResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\ScenarioResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\Status;

/*
 * STA-013 — direct coverage of the value-object helpers the runner, the
 * reporter and the matrix updater all lean on. The behaviour-level tests
 * cover the happy path indirectly; these probes pin down passed()/toArray()
 * shapes so a regression in serialisation surfaces here first.
 */

it('AssertionResult::passed reflects the Pass status only', function (): void {
    $pass = new AssertionResult('ok', Status::Pass, 'fine');
    $fail = new AssertionResult('oops', Status::Fail, 'bad');
    $partial = new AssertionResult('soft', Status::Partial, 'deviates');

    expect($pass->passed())->toBeTrue();
    expect($fail->passed())->toBeFalse();
    expect($partial->passed())->toBeFalse();
});

it('AssertionResult::toArray serialises every field, with spec optional', function (): void {
    $full = new AssertionResult('with-spec', Status::Pass, 'msg', '§ 9.2.4');
    expect($full->toArray())->toBe([
        'name' => 'with-spec',
        'status' => 'pass',
        'message' => 'msg',
        'spec' => '§ 9.2.4',
    ]);

    $bare = new AssertionResult('bare', Status::Fail);
    expect($bare->toArray())->toBe([
        'name' => 'bare',
        'status' => 'fail',
        'message' => '',
        'spec' => null,
    ]);
});

it('ScenarioResult counts passed/failed/total assertions independently', function (): void {
    $result = new ScenarioResult(
        name: 'mixed scenario',
        conformanceClass: 'Test',
        status: Status::Fail,
        assertions: [
            new AssertionResult('p1', Status::Pass),
            new AssertionResult('p2', Status::Pass),
            new AssertionResult('f1', Status::Fail),
            new AssertionResult('soft', Status::Partial),
        ],
    );

    expect($result->passedCount())->toBe(2);
    expect($result->failedCount())->toBe(1);
    expect($result->totalCount())->toBe(4);
});

it('ScenarioResult::toArray flattens nested AssertionResults and surfaces oracle diff + notes', function (): void {
    $result = new ScenarioResult(
        name: 'core',
        conformanceClass: 'Core / Sensing',
        status: Status::Pass,
        assertions: [new AssertionResult('GET /', Status::Pass, 'HTTP 200', '§ 9.2.1')],
        oracleDiff: ['oracle diff line 1', 'oracle diff line 2'],
        notes: 'oracle reachable',
    );

    expect($result->toArray())->toBe([
        'name' => 'core',
        'conformanceClass' => 'Core / Sensing',
        'status' => 'pass',
        'assertions' => [[
            'name' => 'GET /',
            'status' => 'pass',
            'message' => 'HTTP 200',
            'spec' => '§ 9.2.1',
        ]],
        'oracleDiff' => ['oracle diff line 1', 'oracle diff line 2'],
        'notes' => 'oracle reachable',
    ]);
});
