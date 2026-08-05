<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\AssertionResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\ConformanceScenarioContract;
use Collaborall\TestbedSensordataServer\Services\Conformance\ScenarioResult;
use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Collaborall\TestbedSensordataServer\Services\Conformance\Status;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Shared infrastructure for every conformance scenario: assertion
 * recording, status rollup, response envelope inspection.
 *
 * Subclasses implement {@see runAssertions()} and use the protected
 * `assert*` helpers. The base class composes the {@see ScenarioResult}
 * and applies the same status reduction rule across the board so the
 * runner and reporter never have to second-guess severity.
 */
abstract class AbstractScenario implements ConformanceScenarioContract
{
    /** @var list<AssertionResult> */
    private array $assertions = [];

    /** @var list<string> */
    private array $oracleDiff = [];

    private string $notes = '';

    abstract public function name(): string;

    abstract public function conformanceClass(): string;

    /**
     * @return list<string>
     */
    public function entities(): array
    {
        return [];
    }

    /**
     * Subclass entry-point. Implementations should call the protected
     * helpers exclusively; they own the per-assertion bookkeeping.
     */
    abstract protected function runAssertions(StaClient $sta, ?StaClient $oracle): void;

    public function run(StaClient $sta, ?StaClient $oracle = null): ScenarioResult
    {
        $this->assertions = [];
        $this->oracleDiff = [];
        $this->notes = '';

        try {
            $this->runAssertions($sta, $oracle);
        } catch (Throwable $e) {
            $this->assertions[] = new AssertionResult(
                name: 'scenario execution',
                status: Status::Fail,
                message: 'uncaught exception: '.$e::class.': '.$e->getMessage(),
            );
        }

        return new ScenarioResult(
            name: $this->name(),
            conformanceClass: $this->conformanceClass(),
            status: $this->rollup(),
            assertions: $this->assertions,
            oracleDiff: $this->oracleDiff,
            notes: $this->notes,
        );
    }

    protected function assertStatus(Response $response, int $expected, string $label, ?string $spec = null): void
    {
        $actual = $response->status();
        if ($actual === $expected) {
            $this->assertions[] = new AssertionResult($label, Status::Pass, "HTTP {$actual}", $spec);

            return;
        }
        $this->assertions[] = new AssertionResult(
            name: $label,
            status: Status::Fail,
            message: "expected HTTP {$expected}, got {$actual}: ".$this->snippet($response),
            spec: $spec,
        );
    }

    /**
     * Assert the response is one of the listed statuses. Used by error
     * scenarios where 400 / 422 are both spec-compliant depending on the
     * server's envelope policy.
     *
     * @param list<int> $expected
     */
    protected function assertStatusOneOf(Response $response, array $expected, string $label, ?string $spec = null): void
    {
        $actual = $response->status();
        if (in_array($actual, $expected, true)) {
            $this->assertions[] = new AssertionResult($label, Status::Pass, "HTTP {$actual}", $spec);

            return;
        }
        $this->assertions[] = new AssertionResult(
            name: $label,
            status: Status::Fail,
            message: 'expected one of HTTP '.implode('/', $expected).", got {$actual}: ".$this->snippet($response),
            spec: $spec,
        );
    }

    /**
     * @param array<string,mixed> $payload
     */
    protected function assertJsonHasKey(array $payload, string $key, string $label, ?string $spec = null): void
    {
        if (array_key_exists($key, $payload)) {
            $this->assertions[] = new AssertionResult($label, Status::Pass, "key '{$key}' present", $spec);

            return;
        }
        $this->assertions[] = new AssertionResult(
            name: $label,
            status: Status::Fail,
            message: "missing key '{$key}' in response",
            spec: $spec,
        );
    }

    protected function assertTrue(bool $condition, string $label, string $message, ?string $spec = null): void
    {
        $this->assertions[] = new AssertionResult(
            name: $label,
            status: $condition ? Status::Pass : Status::Fail,
            message: $message,
            spec: $spec,
        );
    }

    protected function note(string $line): void
    {
        $this->notes = $this->notes === '' ? $line : $this->notes."\n".$line;
    }

    protected function recordOracleDiff(string $line): void
    {
        $this->oracleDiff[] = $line;
    }

    /**
     * Decode a JSON response body, defaulting to an empty array on
     * malformed input so callers can keep their assertion chain
     * straight. The body's malformed-ness is surfaced as its own
     * assertion via {@see assertJsonBody()}.
     *
     * @return array<string,mixed>
     */
    protected function decode(Response $response): array
    {
        try {
            $decoded = $response->json();
        } catch (Throwable) {
            return [];
        }
        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<string,mixed> $decoded */
        return $decoded;
    }

    protected function assertJsonBody(Response $response, string $label): void
    {
        try {
            $decoded = $response->json();
        } catch (Throwable $e) {
            $this->assertions[] = new AssertionResult($label, Status::Fail, 'response body is not JSON: '.$e->getMessage());

            return;
        }
        $this->assertions[] = new AssertionResult(
            name: $label,
            status: is_array($decoded) ? Status::Pass : Status::Fail,
            message: is_array($decoded) ? 'parses as JSON object/array' : 'body did not decode to a JSON object',
        );
    }

    private function rollup(): Status
    {
        $worst = Status::Pass;
        foreach ($this->assertions as $a) {
            if ($a->status->worseThan($worst)) {
                $worst = $a->status;
            }
        }

        return $worst;
    }

    private function snippet(Response $response): string
    {
        $body = (string) $response->body();

        return strlen($body) > 200 ? substr($body, 0, 200).'…' : $body;
    }
}
