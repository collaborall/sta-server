<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

/**
 * Sibling of {@see EmitsExpandedRelations}. Owns the per-resource decision
 * of which property keys to keep / drop when the request carried `$select`.
 *
 * Spec reference: OGC 15-078r6 § 9.4.4. When `$select` is present, the
 * response includes ONLY the projected properties plus the mandatory OGC
 * bookkeeping (`@iot.id`, `@iot.selfLink`) plus any inlined expanded
 * navigations (per § 9.4.4 `$expand` implies inclusion). When `$select` is
 * absent, the trait passes the payload through unchanged.
 *
 * Architectural decision per STA-010b review carryover (ADR-0013
 * Subsequent Revisions, STA-010c): this is a SIBLING trait to
 * `EmitsExpandedRelations`, NOT an extension of it. The two traits handle
 * orthogonal concerns:
 *
 * - `EmitsExpandedRelations` — link vs inlined per navigation relation
 * - `EmitsSelectedProperties` — include vs omit per property key
 *
 * A resource composes both traits and applies them in this order: emit
 * the full payload (with navigation links or inlined relations per
 * `$expand`), then filter the result down to the selected keys (per
 * `$select`). The order matters because `$select` is the last operation
 * on the payload — only the selected keys survive into the wire shape.
 */
trait EmitsSelectedProperties
{
    /**
     * The OGC property names the Resource should keep when emitting.
     * Empty list means "no `$select` was supplied — keep everything".
     *
     * Non-empty list means the projector validated a client-supplied
     * `$select`; the Resource keeps only these keys plus the mandatory
     * bookkeeping.
     *
     * @var list<string>
     */
    private array $selectedProperties = [];

    /**
     * Fluent setter — pass the projector's resolved property list before
     * calling `toArray()` so the emission switches see the right context.
     *
     * @param list<string> $selected
     */
    public function selected(array $selected): static
    {
        $this->selectedProperties = $selected;

        return $this;
    }

    /**
     * Filter a fully-emitted payload down to the OGC `$select` projection.
     *
     * When `$select` was not supplied, returns `$payload` unchanged. When
     * `$select` was supplied, returns the payload restricted to:
     * - the mandatory OGC bookkeeping keys (`@iot.id`, `@iot.selfLink`)
     * - the selected property keys (case-sensitive against the payload
     *   keys — the entity is the canonical-case source)
     * - any expanded-navigation keys (whether named in `$select` or not —
     *   `$expand` implies inclusion per OGC § 9.4.4)
     *
     * Unselected navigation links (e.g. `Datastreams@iot.navigationLink`)
     * are dropped. That matches the OGC contract: the client explicitly
     * opted out by not naming them.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withSelection(array $payload): array
    {
        if ($this->selectedProperties === []) {
            return $payload;
        }

        $kept = [];
        foreach ($payload as $key => $value) {
            if ($this->shouldKeepKey($key)) {
                $kept[$key] = $value;
            }
        }

        return $kept;
    }

    private function shouldKeepKey(string $key): bool
    {
        // Mandatory OGC bookkeeping — always kept regardless of `$select`.
        if ($key === '@iot.id' || $key === '@iot.selfLink') {
            return true;
        }

        // Exact match against the selected list. This handles both the
        // scalar property case (`name`, `description`) and the OGC
        // navigation-as-emitted-key case (`Datastreams` when expanded
        // inline replaces `Datastreams@iot.navigationLink`).
        if (in_array($key, $this->selectedProperties, true)) {
            return true;
        }

        // Navigation links — `Datastreams@iot.navigationLink` etc. —
        // keep when the underlying navigation name is in the selected
        // list (the client opted in even without expanding).
        $atIot = strpos($key, '@iot.');
        if ($atIot !== false) {
            $navigationName = substr($key, 0, $atIot);
            if ($navigationName !== '' && in_array($navigationName, $this->selectedProperties, true)) {
                return true;
            }
        }

        return false;
    }
}
