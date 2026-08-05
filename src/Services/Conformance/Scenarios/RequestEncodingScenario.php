<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;

/**
 * Request-encoding conformance — OGC 15-078r6 § 9.2.5 / § 9.3.2.
 *
 * Asserts JSON bodies are required for write requests and that the
 * server rejects malformed bodies with a 4xx (the OGC spec accepts
 * either 400 or 422 here; the STA package returns 422 for well-formed
 * JSON that fails validation per RULES.md R4.5).
 *
 * STA-013 — replaces the per-entity "POST missing required field"
 * smoke checks that every prior STA-00N ticket ran by hand.
 */
final class RequestEncodingScenario extends AbstractScenario
{
    public function name(): string
    {
        return 'Request encoding — JSON validation + missing-field 4xx';
    }

    public function conformanceClass(): string
    {
        return 'Request encoding';
    }

    protected function runAssertions(StaClient $sta, ?StaClient $oracle): void
    {
        $missingName = $sta->post('Things', [
            'description' => 'STA-013 RequestEncoding probe — payload missing name on purpose.',
        ]);
        $this->assertStatusOneOf($missingName, [400, 422], 'POST /Things missing name → 4xx', '§ 9.2.5');
        $body = $this->decode($missingName);
        $this->assertJsonHasKey($body, 'error', 'error response carries .error envelope', '§ 9.4.2');

        $missingDescription = $sta->post('Things', [
            'name' => 'STA-013 missing-description probe',
        ]);
        $this->assertStatusOneOf($missingDescription, [400, 422], 'POST /Things missing description → 4xx', '§ 9.2.5');
    }
}
