<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use InvalidArgumentException;

/**
 * Parsed `$select` value — a list of OGC PascalCase property names on the
 * current entity. Nested paths (`Datastream/name`) are not supported per
 * RULES.md R5.4 and are rejected at parse time by {@see Parser::parseSelect()}.
 *
 * Spec reference: OGC 15-078r6 § 9.4.4. The OGC envelope `target` for any
 * downstream validation error is `$select` (see SelectProjector).
 *
 * Note: this AST node is NOT visited by {@see NodeVisitor}. `$select` is
 * applied at the Resource emission boundary (see EmitsSelectedProperties)
 * rather than at the SQL SELECT clause — see ADR-0013 Subsequent Revisions
 * for the rationale (mandatory OGC bookkeeping `@iot.id`/`@iot.selfLink`
 * needs the primary key + FK columns regardless of what the client asked
 * for, so projecting at the SQL layer would mean re-adding them on every
 * entity).
 */
final readonly class SelectList
{
    /**
     * @param list<string> $properties PascalCase property names (or
     *                                 camelCase per the entity's `odataProperties()` allowlist convention).
     */
    public function __construct(public array $properties)
    {
        if ($properties === []) {
            throw new InvalidArgumentException('SelectList requires at least one property.');
        }
        foreach ($properties as $property) {
            if ($property === '') {
                throw new InvalidArgumentException('SelectList property names must be non-empty.');
            }
        }
    }
}
