<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Override;

/**
 * $orderby conformance — OGC 15-078r6 § 9.4.4.
 *
 * Smoke: `Things?$orderby=name asc` returns 200; unknown property
 * returns 400. Mirrors STA-010c S3 + S8.
 */
final class OrderByScenario extends AbstractScenario
{
    public function name(): string
    {
        return '$orderby — name asc smoke + unknown-property 400';
    }

    public function conformanceClass(): string
    {
        return '$orderby';
    }

    #[Override]
    public function entities(): array
    {
        return ['Things'];
    }

    protected function runAssertions(StaClient $sta, ?StaClient $oracle): void
    {
        $ok = $sta->get('Things', ['$orderby' => 'name asc']);
        $this->assertStatus($ok, 200, 'Things?$orderby=name asc → 200', '§ 9.4.4');

        $bad = $sta->get('Things', ['$orderby' => 'noSuchProperty asc']);
        $this->assertStatus($bad, 400, 'Things?$orderby=noSuchProperty asc → 400', '§ 9.4.4');
    }
}
