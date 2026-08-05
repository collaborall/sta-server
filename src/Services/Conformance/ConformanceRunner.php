<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance;

use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\CoreSensingScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\CudScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\ExpandScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\FilterScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\OrderByScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\RequestEncodingScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\ResourcePathScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\ResponseEncodingScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\SelectScenario;

/**
 * Orchestrates the conformance scenarios + collects the {@see ScenarioResult}
 * list the command, reporter and matrix updater consume.
 *
 * The runner accepts a pre-built scenario list so tests can inject a
 * stub set without going through the default registration; production
 * callers use {@see defaults()} to get the canonical lineup.
 *
 * STA-013 — see docs/adr/0016-conformance-runner.md.
 */
final readonly class ConformanceRunner
{
    /**
     * @param list<ConformanceScenarioContract> $scenarios
     */
    public function __construct(
        private array $scenarios,
        private StaClient $sta,
        private ?StaClient $oracle = null,
    ) {}

    /**
     * Build the runner with the canonical scenario list. Order matters —
     * Core/Sensing runs first so a regression there is at the top of the
     * HTML report.
     *
     * @param list<string> $onlyEntities empty list ⇒ all
     */
    public static function defaults(StaClient $sta, ?StaClient $oracle = null, array $onlyEntities = []): self
    {
        $all = [
            new CoreSensingScenario,
            new ResourcePathScenario,
            new RequestEncodingScenario,
            new ResponseEncodingScenario,
            new CudScenario,
            new FilterScenario,
            new ExpandScenario,
            new OrderByScenario,
            new SelectScenario,
        ];

        if ($onlyEntities === []) {
            return new self($all, $sta, $oracle);
        }

        $filtered = [];
        foreach ($all as $scenario) {
            $entities = $scenario->entities();
            // reason: scenarios that don't pin entities (request/response
            // encoding, filter/expand/orderby/select smoke) apply to every
            // run regardless of the --entities filter. Per-entity scenarios
            // are included only when at least one of their entities matches.
            if ($entities === []) {
                $filtered[] = $scenario;

                continue;
            }
            if (array_intersect($entities, $onlyEntities) !== []) {
                $filtered[] = $scenario;
            }
        }

        return new self($filtered, $sta, $oracle);
    }

    /**
     * @return list<ScenarioResult>
     */
    public function run(): array
    {
        $results = [];
        foreach ($this->scenarios as $scenario) {
            $results[] = $scenario->run($this->sta, $this->oracle);
        }

        return $results;
    }

    /**
     * @return list<ConformanceScenarioContract>
     */
    public function scenarios(): array
    {
        return $this->scenarios;
    }

    /**
     * Reduce a list of results to a single status, used by the command
     * to choose an exit code. `Fail` propagates up unconditionally;
     * `Partial` is treated as success because every partial is a
     * documented deviation in OGC-COMPLIANCE.md.
     *
     * @param list<ScenarioResult> $results
     */
    public static function rollup(array $results): Status
    {
        $worst = Status::Pass;
        foreach ($results as $result) {
            if ($result->status->worseThan($worst)) {
                $worst = $result->status;
            }
        }

        return $worst;
    }
}
