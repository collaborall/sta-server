<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

/**
 * Marker interface for Eloquent entities that expose OData-expandable
 * navigation properties.
 *
 * Per ADR-0013 (subsequent revisions for STA-010b) every entity that wants
 * to be expandable returns a map from the OGC navigation property name —
 * PascalCase, exactly as the spec spells it (e.g. `Datastreams`,
 * `FeatureOfInterest`) — to the Eloquent relation method name on the
 * model. The planner ({@see ExpandPlanner}) walks this map to translate a
 * parsed `$expand` into Eloquent `with()` directives.
 *
 * Mirrors {@see OdataFilterableEntity} in shape. The map's values are
 * hard-coded relation method names baked into the entity source — they
 * never carry user input. This is the load-bearing invariant that bounds
 * the planner's exposure to user-supplied navigation strings (RULES.md
 * R5.4): a navigation path is only expandable if the entity opted it in.
 */
interface OdataExpandableEntity
{
    /**
     * @return array<string, string> Map of `OGC-navigation-property-name => relation-method-name`.
     */
    public static function odataExpandableRelations(): array;
}
