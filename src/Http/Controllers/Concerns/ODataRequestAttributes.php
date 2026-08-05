<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers\Concerns;

/**
 * Request-attribute keys shared between the OData controller pipeline
 * ({@see HandlesODataQuery}, the writer) and the resource emission layer
 * ({@see EmitsExpandedRelations},
 * the reader).
 *
 * A dedicated holder rather than a trait constant: PHPStan (correctly)
 * forbids accessing a constant through a trait name, and the writer and
 * reader live in two different traits that do not compose into one class.
 * Centralising the key here keeps the contract in one place and lets both
 * sides reference it as a normal class constant.
 */
final class ODataRequestAttributes
{
    /**
     * The planner's resolved nested-`$select` projection tree (STA-010c).
     * Written by {@see HandlesODataQuery::applyODataQuery()} and read by the
     * emission trait when it inlines expanded children so each child payload
     * is projected to its own `$expand(...)`-scoped `$select`.
     */
    public const string EXPAND_SELECTION = '_sta_expand_selection';
}
