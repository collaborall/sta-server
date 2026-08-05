<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios;

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Override;

/**
 * Create/Update/Delete conformance — OGC 15-078r6 § 9.3.
 *
 * The CRUD round-trip on Things: POST → PATCH → DELETE. We assert the
 * POST returns 201 with a Location header, PATCH returns 200/204, and
 * DELETE returns 200/204. The STA package's POST-returns-full-entity
 * policy is captured as a documented deviation in OGC-COMPLIANCE.md;
 * the scenario does not enforce body shape on the POST response.
 *
 * STA-013 — replaces the per-ticket CRUD smoke each STA-00N opened.
 */
final class CudScenario extends AbstractScenario
{
    public function name(): string
    {
        return 'CUD — POST + PATCH + DELETE round-trip on Things';
    }

    public function conformanceClass(): string
    {
        return 'Create-Update-Delete';
    }

    #[Override]
    public function entities(): array
    {
        return ['Things'];
    }

    protected function runAssertions(StaClient $sta, ?StaClient $oracle): void
    {
        $post = $sta->post('Things', [
            'name' => 'STA-013 CUD probe',
            'description' => 'POST → PATCH → DELETE round-trip; safe to delete.',
        ]);
        $this->assertStatus($post, 201, 'POST /Things → 201', '§ 9.3.4');

        $body = $this->decode($post);
        $id = isset($body['@iot.id']) && (is_int($body['@iot.id']) || is_string($body['@iot.id']))
            ? (int) $body['@iot.id']
            : null;
        $this->assertTrue($id !== null, 'POST response carries @iot.id', $id !== null ? "id={$id}" : 'missing', '§ 9.2.4');

        $location = $post->header('Location');
        $this->assertTrue(is_string($location) && $location !== '', 'POST response carries Location header', is_string($location) ? $location : 'missing', '§ 9.3.4');

        if ($id === null) {
            return;
        }

        $patch = $sta->patch("Things({$id})", [
            'description' => 'STA-013 CUD probe — updated by PATCH.',
        ]);
        $this->assertStatusOneOf($patch, [200, 204], "PATCH /Things({$id}) → 200/204", '§ 9.3.5');

        $delete = $sta->delete("Things({$id})");
        $this->assertStatusOneOf($delete, [200, 204], "DELETE /Things({$id}) → 200/204", '§ 9.3.6');

        $gone = $sta->get("Things({$id})");
        $this->assertStatus($gone, 404, "GET /Things({$id}) after DELETE → 404", '§ 9.3.3');
    }
}
