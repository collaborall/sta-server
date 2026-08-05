<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Override;

/**
 * Core / Sensing conformance class.
 *
 * Implements OGC 15-078r6 § 8.2 — the capabilities document must advertise
 * all eight entity sets, and every entity set must respond 200 to a GET on
 * the collection endpoint. This is the smoke test that gates everything
 * else; if it fails, the rest of the runner output is noise.
 *
 * STA-013 — replaces the manual "GET each entity set" check that every
 * prior STA-00N oracle diff opened with.
 */
final class CoreSensingScenario extends AbstractScenario
{
    /** @var list<string> */
    private const array ENTITY_SETS = [
        'Things',
        'Locations',
        'HistoricalLocations',
        'Datastreams',
        'Sensors',
        'ObservedProperties',
        'Observations',
        'FeaturesOfInterest',
    ];

    public function name(): string
    {
        return 'Core / Sensing — capabilities + entity-set GETs';
    }

    public function conformanceClass(): string
    {
        return 'Core / Sensing';
    }

    #[Override]
    public function entities(): array
    {
        return self::ENTITY_SETS;
    }

    protected function runAssertions(StaClient $sta, ?StaClient $oracle): void
    {
        $root = $sta->get('/');
        $this->assertStatus($root, 200, 'GET / capabilities document', '§ 9.2.1');
        $rootBody = $this->decode($root);
        $this->assertJsonHasKey($rootBody, 'value', 'capabilities .value present', '§ 9.2.1');

        $advertised = [];
        if (isset($rootBody['value']) && is_array($rootBody['value'])) {
            /** @var list<mixed> $value */
            $value = array_values($rootBody['value']);
            foreach ($value as $entry) {
                if (is_array($entry) && isset($entry['name']) && is_string($entry['name'])) {
                    $advertised[] = $entry['name'];
                }
            }
        }

        foreach (self::ENTITY_SETS as $set) {
            $this->assertTrue(
                in_array($set, $advertised, true),
                "capabilities advertises {$set}",
                in_array($set, $advertised, true) ? 'listed' : 'missing from .value',
                '§ 9.2.1',
            );

            $response = $sta->get($set);
            $this->assertStatus($response, 200, "GET /{$set}", '§ 9.2.4');
            $payload = $this->decode($response);
            $this->assertJsonHasKey($payload, 'value', "/{$set} response has .value array", '§ 9.2.4');
        }

        if ($oracle?->reachable() === true) {
            $oracleRoot = $oracle->get('/');
            $this->recordOracleDiff('reference GET / status: '.$oracleRoot->status());
            $this->recordOracleDiff('STA   GET / status: '.$root->status());
        } else {
            $this->note('oracle diff skipped: server not reachable.');
        }
    }
}
