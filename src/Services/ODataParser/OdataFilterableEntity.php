<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

/**
 * Marker interface for Eloquent entities that expose OData-filterable
 * properties.
 *
 * Per ADR-0013 every entity that wants to be filterable returns a map from
 * the OData property name (case-insensitive match — the entity decides the
 * canonical case) to the snake_case DB column name. Properties absent from
 * the map are not filterable; the visitor rejects them with STA-400 before
 * any query builder call is made.
 *
 * The map's values are hard-coded column names baked into the entity source
 * — they never carry user input. This is the load-bearing invariant that
 * makes the visitor SQL-injection safe.
 */
interface OdataFilterableEntity
{
    /**
     * @return array<string, string> Map of `odata-property-name => column-name`.
     */
    public static function odataProperties(): array;

    /**
     * The OGC property names a client may name in `$select`.
     *
     * This is a SUPERSET of {@see self::odataProperties()} keys: `$select`
     * additionally exposes complex / JSON / geometry / temporal properties the
     * Resource emits (e.g. `properties`, `location`, `unitOfMeasurement`,
     * `result`) which are not simple `$filter`-able scalar columns. Validating
     * `$select` against the narrower filter allowlist wrongly rejected those
     * (STA-400 "unknown property 'properties'"), so the two concerns are kept
     * distinct.
     *
     * @return list<string>
     */
    public static function odataSelectableProperties(): array;
}
