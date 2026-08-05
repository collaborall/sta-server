<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Override;

/**
 * Resource path conformance class — OGC 15-078r6 § 9.2.3.
 *
 * Asserts the parentheses-enclosed id grammar (`Things(1)`) and that a
 * 404 is returned for a non-existent id rather than a 400. The latter
 * is a frequent reference-server drift point — community issues report 400/500
 * depending on internal state.
 *
 * STA-013 — replaces the parentheses-grammar smoke that every prior
 * STA-00N ticket opened with against the reference server. We seed a Thing via POST,
 * exercise the single-entity path, then delete it.
 */
final class ResourcePathScenario extends AbstractScenario
{
    public function name(): string
    {
        return 'Resource path — parentheses grammar + 404 semantics';
    }

    public function conformanceClass(): string
    {
        return 'Resource path';
    }

    #[Override]
    public function entities(): array
    {
        return ['Things'];
    }

    protected function runAssertions(StaClient $sta, ?StaClient $oracle): void
    {
        $created = $sta->post('Things', [
            'name' => 'sta:conformance ResourcePath Thing',
            'description' => 'Created by STA-013 conformance runner — safe to delete.',
        ]);
        $this->assertStatus($created, 201, 'POST /Things → 201 Created', '§ 9.3.4');
        $body = $this->decode($created);
        $id = isset($body['@iot.id']) && (is_int($body['@iot.id']) || is_string($body['@iot.id']))
            ? (int) $body['@iot.id']
            : null;
        $this->assertTrue($id !== null, 'POST response carries @iot.id', $id !== null ? "id={$id}" : 'missing @iot.id', '§ 9.2.4');

        if ($id === null) {
            return;
        }

        $single = $sta->get("Things({$id})");
        $this->assertStatus($single, 200, "GET /Things({$id}) → 200", '§ 9.2.3');
        $singleBody = $this->decode($single);
        $this->assertJsonHasKey($singleBody, '@iot.id', 'single entity carries @iot.id', '§ 9.2.4');
        $this->assertJsonHasKey($singleBody, '@iot.selfLink', 'single entity carries @iot.selfLink', '§ 9.2.4');

        $missing = $sta->get('Things(999999999)');
        $this->assertStatus($missing, 404, 'GET /Things(999999999) → 404', '§ 9.3.3');

        // The cleanup leg is best-effort — a failed DELETE is recorded
        // but does not flip the scenario red, because the smoke
        // properties have already been observed.
        $delete = $sta->delete("Things({$id})");
        $this->assertStatusOneOf($delete, [200, 204], "DELETE /Things({$id}) cleanup", '§ 9.3.6');

        if ($oracle?->reachable() === true) {
            $oracleMissing = $oracle->get('Things(999999999)');
            $this->recordOracleDiff('reference GET Things(999999999) status: '.$oracleMissing->status());
            $this->recordOracleDiff('STA   GET Things(999999999) status: '.$missing->status());
        }
    }
}
