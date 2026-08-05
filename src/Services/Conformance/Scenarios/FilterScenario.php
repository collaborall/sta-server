<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Override;

/**
 * $filter conformance — OGC 15-078r6 § 9.4.5.
 *
 * Covers a Match smoke for `eq` + a malformed-input check that exercises
 * RULES.md R5.3 (malformed $filter returns 400, not 500). Mirrors the
 * STA-010a manual oracle diff scenarios S1 and S6.
 */
final class FilterScenario extends AbstractScenario
{
    public function name(): string
    {
        return '$filter — eq smoke + malformed-input 400';
    }

    public function conformanceClass(): string
    {
        return '$filter (basic)';
    }

    #[Override]
    public function entities(): array
    {
        return ['Things'];
    }

    protected function runAssertions(StaClient $sta, ?StaClient $oracle): void
    {
        $ok = $sta->get('Things', ['$filter' => "name eq 'no-such-name-STA013'"]);
        $this->assertStatus($ok, 200, "Things?\$filter=name eq 'no-such-name-STA013' → 200", '§ 9.4.5');

        $bad = $sta->get('Things', ['$filter' => 'eq']);
        $this->assertStatus($bad, 400, 'Things?$filter=eq (malformed) → 400', '§ 9.4.5');
        $body = $this->decode($bad);
        $this->assertJsonHasKey($body, 'error', 'malformed-$filter response carries .error envelope', '§ 9.4.2');
    }
}
