<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use InvalidArgumentException;

/**
 * Parsed `$orderby` value — an ordered list of `<property> [asc|desc]`
 * pairs. Applied in declaration order against the Eloquent builder by
 * {@see OrderByPlanner}.
 *
 * Spec reference: OGC 15-078r6 § 9.4.5. Properties must live on the current
 * entity (nested paths rejected per RULES.md R5.4).
 */
final readonly class OrderByList
{
    /**
     * @param list<OrderByItem> $items
     */
    public function __construct(public array $items)
    {
        if ($items === []) {
            throw new InvalidArgumentException('OrderByList requires at least one item.');
        }
    }
}
