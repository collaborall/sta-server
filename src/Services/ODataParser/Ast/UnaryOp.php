<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use Collaborall\TestbedSensordataServer\Services\ODataParser\NodeVisitor;
use InvalidArgumentException;

/**
 * Unary operator node in an OData `$filter` AST.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.1. STA-010a supports the single unary
 * boolean operator `not`; structured for future negation-like operators
 * (e.g. arithmetic negation would land here under STA-010 follow-ups).
 */
final readonly class UnaryOp extends Node
{
    public const string OP_NOT = 'not';

    /**
     * @var list<string>
     */
    public const array OPERATORS = [self::OP_NOT];

    public function __construct(
        public string $operator,
        public Node $operand,
    ) {
        if (! in_array($operator, self::OPERATORS, true)) {
            throw new InvalidArgumentException("Unknown unary operator: {$operator}");
        }
    }

    public function accept(NodeVisitor $visitor): mixed
    {
        return $visitor->visitUnaryOp($this);
    }
}
