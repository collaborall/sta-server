<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\SelectList;

/**
 * Validates a parsed `$select` against the current entity's allowlist and
 * produces the set of OGC property names a Resource should emit.
 *
 * Spec reference: OGC 15-078r6 § 9.4.4. Per the spec, when `$select` is
 * present, the response includes only the projected properties plus the
 * mandatory bookkeeping (`@iot.id`, `@iot.selfLink`). Per § 9.4.4 the
 * `$expand` option implies a select on the expanded navigation — so a
 * `$select=name&$expand=Datastreams` request emits `name` AND the inlined
 * `Datastreams` collection. Unselected navigation links are NOT emitted —
 * the client explicitly opted out by not naming them.
 *
 * Per ADR-0013 (STA-010c Subsequent Revisions) the projection happens at
 * the Resource emission boundary, NOT at the SQL `SELECT` clause:
 *
 * - Eloquent's `select(['col1', 'col2'])` drops the primary key from the
 *   row, which breaks `@iot.id` emission and downstream `@iot.selfLink`
 *   construction.
 * - The mandatory OGC bookkeeping needs the primary key + the FK columns
 *   that drive `<Rel>@iot.navigationLink` URLs regardless of what the
 *   client asked for.
 *
 * Projecting at the Resource layer keeps the SQL surface untouched and
 * keeps the OGC contract intact across all eight entities. The trade-off
 * is a marginal over-fetch from Postgres; on the testbed dataset the
 * cost is dominated by the request round-trip in any case.
 *
 * Per RULES.md R5.4 nested paths (`Datastream/name`) are rejected at the
 * parser level; this projector only sees flat property names.
 *
 * Per RULES.md R5.5 the projector never touches the SQL surface — there is
 * no SQL-injection vector here. The OdataFilterableEntity allowlist is
 * still load-bearing for `$orderby` (which DOES touch SQL); reusing it for
 * `$select` keeps the per-entity exposure surface visible in one place.
 */
final readonly class SelectProjector
{
    /**
     * OGC control-information annotations a client may name in `$select`
     * (OGC 15-078r6 § 9.2.1). These are always emitted as mandatory
     * bookkeeping, so naming them is a no-op beyond making the projection
     * active — but the projector must accept them rather than reject them as
     * "unknown property". `@iot.navigationLink` / `@iot.count` are relation-
     * scoped, not standalone select targets, so they are intentionally
     * excluded here.
     *
     * @var list<string>
     */
    private const array SELECTABLE_ANNOTATIONS = ['@iot.id', '@iot.selfLink'];

    /**
     * Validate a parsed `$select` against the entity's
     * `odataSelectableProperties()` allowlist and return the canonical list of
     * OGC property names to emit. Unknown properties throw STA-400 with
     * `target: $select` and the offending name in the message.
     *
     * The returned list is the union of:
     * - the client-supplied property names (case-sensitive match against
     *   the allowlist keys — the entity is the canonical-case source)
     * - any top-level expanded navigation names (OGC § 9.4.4 — `$expand`
     *   implies inclusion). Nested expansions don't affect the top-level
     *   set; resources handle their own nested emission through the
     *   `EmitsExpandedRelations` trait.
     *
     * The mandatory `@iot.id` / `@iot.selfLink` are added by the Resource
     * trait, not here — they're emission-layer concerns, not allowlist
     * decisions.
     *
     * @param class-string<OdataFilterableEntity> $entityClass
     * @param list<string> $expandedRelations Top-level navigation names
     *                                        the ExpandPlanner resolved.
     * @return list<string> The OGC property names the Resource should
     *                      keep in its payload.
     */
    public function project(SelectList $list, string $entityClass, array $expandedRelations): array
    {
        $allowed = $entityClass::odataSelectableProperties();

        $kept = [];
        foreach ($list->properties as $property) {
            // Two valid sources: a property the entity exposes for `$select`
            // (a superset of the filterable scalars — it also covers complex
            // JSON/geometry/temporal fields such as `properties`), OR a
            // navigation name the client also expanded. The second case is
            // OGC § 9.4.4's "$expand implies select" inverse — a client may
            // opt in to an expanded relation by naming it in `$select`.
            if (in_array($property, $allowed, true)) {
                $kept[] = $property;

                continue;
            }
            if (in_array($property, $expandedRelations, true)) {
                $kept[] = $property;

                continue;
            }
            // OGC control-information annotations (`@iot.id`,
            // `@iot.selfLink`) are always-valid select targets. Keeping them
            // in the projection is harmless — `EmitsSelectedProperties`
            // treats them as mandatory bookkeeping regardless — but naming
            // one must not raise "unknown property".
            if (in_array($property, self::SELECTABLE_ANNOTATIONS, true)) {
                $kept[] = $property;

                continue;
            }

            throw ODataParseException::forSelect(
                "unknown property '{$property}' on the requested entity",
            );
        }

        // OGC § 9.4.4 — `$expand` implies selection. Even if the client
        // did not name an expanded relation in `$select`, we keep it
        // because they explicitly asked for it via `$expand`. Without
        // this the response would carry the expanded data on the wire
        // but the Resource would strip it back out — confusing.
        foreach ($expandedRelations as $relation) {
            if (! in_array($relation, $kept, true)) {
                $kept[] = $relation;
            }
        }

        return $kept;
    }
}
