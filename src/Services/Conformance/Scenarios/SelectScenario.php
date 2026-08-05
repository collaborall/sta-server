<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Override;

/**
 * $select conformance — OGC 15-078r6 § 9.4.4.
 *
 * Smoke: `Things?$select=name` returns 200; unknown property returns
 * 400 (RULES.md R5.4). Mirrors STA-010c S1 + S7.
 */
final class SelectScenario extends AbstractScenario
{
    public function name(): string
    {
        return '$select — name projection + unknown-property 400';
    }

    public function conformanceClass(): string
    {
        return '$select';
    }

    #[Override]
    public function entities(): array
    {
        return ['Things'];
    }

    protected function runAssertions(StaClient $sta, ?StaClient $oracle): void
    {
        $ok = $sta->get('Things', ['$select' => 'name']);
        $this->assertStatus($ok, 200, 'Things?$select=name → 200', '§ 9.4.4');

        $bad = $sta->get('Things', ['$select' => 'noSuchProperty']);
        $this->assertStatus($bad, 400, 'Things?$select=noSuchProperty → 400', '§ 9.4.4');
    }
}
