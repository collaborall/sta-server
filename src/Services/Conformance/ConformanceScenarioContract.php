<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance;

/**
 * Contract every conformance scenario class implements.
 *
 * Scenarios are owned by their conformance class (Core, ResourcePath,
 * ResponseEncoding, …) and are self-contained — fixtures are created
 * and torn down inside `run()` via the {@see StaClient}. The matrix
 * updater keys on `conformanceClass()` so adding a scenario does not
 * require updating OGC-COMPLIANCE.md by hand.
 *
 * STA-013 — replaces the manual oracle-diff scenarios documented under
 * the "oracle runtime diff" sections of OGC-COMPLIANCE.md (STA-003,
 * STA-009, STA-010a/b/c).
 */
interface ConformanceScenarioContract
{
    public function name(): string;

    public function conformanceClass(): string;

    /**
     * Subset of entity sets this scenario touches. The runner skips
     * scenarios whose entity set is filtered out by --entities=. The
     * empty list means "applies to all" (used by the request- and
     * response-encoding scenarios).
     *
     * @return list<string>
     */
    public function entities(): array;

    public function run(StaClient $sta, ?StaClient $oracle = null): ScenarioResult;
}
