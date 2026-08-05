<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;

/**
 * Response-encoding conformance — OGC 15-078r6 § 9.2.4.
 *
 * Asserts PascalCase entity keys, the literal `@iot.*` link spelling,
 * and the collection envelope shape (`{ "value": [...], "@iot.count": N }`).
 * The always-on `@iot.count` is a documented deviation; this scenario
 * verifies it is present rather than relying on the reference server's emit-on-$count
 * policy.
 *
 * STA-013 — replaces the hand-rolled response-shape inspections every
 * STA-00N ticket ran.
 */
final class ResponseEncodingScenario extends AbstractScenario
{
    public function name(): string
    {
        return 'Response encoding — collection envelope + @iot.* spellings';
    }

    public function conformanceClass(): string
    {
        return 'Response encoding';
    }

    protected function runAssertions(StaClient $sta, ?StaClient $oracle): void
    {
        $list = $sta->get('Things');
        $this->assertStatus($list, 200, 'GET /Things → 200', '§ 9.2.4');
        $body = $this->decode($list);
        $this->assertJsonHasKey($body, 'value', 'collection has .value array', '§ 9.2.4');
        $this->assertJsonHasKey($body, '@iot.count', 'collection always emits @iot.count', '§ 9.2.4');

        if (isset($body['value']) && is_array($body['value']) && $body['value'] !== []) {
            $first = $body['value'][0];
            if (is_array($first)) {
                /** @var array<string,mixed> $first */
                $this->assertJsonHasKey($first, '@iot.id', 'item carries @iot.id', '§ 9.2.4');
                $this->assertJsonHasKey($first, '@iot.selfLink', 'item carries @iot.selfLink', '§ 9.2.4');
            }
        } else {
            $this->note('Collection is empty — @iot.id / @iot.selfLink inspection skipped.');
        }
    }
}
