<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use Collaborall\TestbedSensordataServer\Services\ODataParser\NodeVisitor;
use InvalidArgumentException;

/**
 * Reference to an entity property in an OData `$filter` expression.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.1. A property reference is a `/`-
 * separated chain of identifiers, e.g. `name` (single-segment) or
 * `Datastream/name` (navigation-property descent). STA-010a only resolves
 * single-segment references — multi-segment refs parse but the visitor
 * rejects them until STA-010b wires `$expand` joins.
 */
final readonly class PropertyRef extends Node
{
    /**
     * @param list<string> $segments
     */
    public function __construct(public array $segments)
    {
        if ($segments === []) {
            throw new InvalidArgumentException('PropertyRef requires at least one segment.');
        }
    }

    public function accept(NodeVisitor $visitor): mixed
    {
        return $visitor->visitPropertyRef($this);
    }
}
