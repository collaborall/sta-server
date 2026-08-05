<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Override;

/**
 * $expand conformance — OGC 15-078r6 § 9.4.3.
 *
 * Smoke checks the documented inlined-collection envelope (intentional
 * deviation: STA emits the OGC collection envelope rather than a bare
 * array). Mirrors STA-010b S1.
 */
final class ExpandScenario extends AbstractScenario
{
    public function name(): string
    {
        return '$expand — Datastreams inlined under Things';
    }

    public function conformanceClass(): string
    {
        return '$expand';
    }

    #[Override]
    public function entities(): array
    {
        return ['Things', 'Datastreams'];
    }

    protected function runAssertions(StaClient $sta, ?StaClient $oracle): void
    {
        $response = $sta->get('Things', ['$expand' => 'Datastreams']);
        $this->assertStatus($response, 200, 'Things?$expand=Datastreams → 200', '§ 9.4.3');
        $body = $this->decode($response);
        $this->assertJsonHasKey($body, 'value', 'response has .value', '§ 9.2.4');

        $bad = $sta->get('Things', ['$expand' => 'Unknown']);
        $this->assertStatus($bad, 400, 'Things?$expand=Unknown → 400', '§ 9.4.3');
    }
}
