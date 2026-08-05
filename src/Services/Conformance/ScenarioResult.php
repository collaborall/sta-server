<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance;

/**
 * Per-scenario rollup: status + assertions + optional oracle diff lines.
 *
 * STA-013 — the {@see ConformanceRunner} composes one of these per
 * registered scenario; the HtmlReporter walks them to render the
 * report; the MatrixUpdater walks them to update OGC-COMPLIANCE.md.
 */
final readonly class ScenarioResult
{
    /**
     * @param list<AssertionResult> $assertions
     * @param list<string> $oracleDiff free-form notes from the optional reference-server runtime comparison
     */
    public function __construct(
        public string $name,
        public string $conformanceClass,
        public Status $status,
        public array $assertions,
        public array $oracleDiff = [],
        public string $notes = '',
    ) {}

    public function passedCount(): int
    {
        return count(array_filter($this->assertions, static fn (AssertionResult $a): bool => $a->status === Status::Pass));
    }

    public function failedCount(): int
    {
        return count(array_filter($this->assertions, static fn (AssertionResult $a): bool => $a->status === Status::Fail));
    }

    public function totalCount(): int
    {
        return count($this->assertions);
    }

    /**
     * @return array{
     *   name:string,
     *   conformanceClass:string,
     *   status:string,
     *   assertions:list<array{name:string,status:string,message:string,spec:?string}>,
     *   oracleDiff:list<string>,
     *   notes:string,
     * }
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'conformanceClass' => $this->conformanceClass,
            'status' => $this->status->value,
            'assertions' => array_map(static fn (AssertionResult $a): array => $a->toArray(), $this->assertions),
            'oracleDiff' => $this->oracleDiff,
            'notes' => $this->notes,
        ];
    }
}
