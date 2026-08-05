<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use Collaborall\TestbedSensordataServer\Services\ODataParser\NodeVisitor;
use InvalidArgumentException;

/**
 * Binary operator node in an OData `$filter` AST.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.1. Carries the eight supported binary
 * operators — six comparison (`eq ne gt ge lt le`) and two boolean
 * (`and or`). The operator is validated in the constructor so an invalid
 * value cannot be constructed by the parser (defence-in-depth alongside
 * the lexer's token classification).
 */
final readonly class BinaryOp extends Node
{
    public const string OP_EQ = 'eq';

    public const string OP_NE = 'ne';

    public const string OP_GT = 'gt';

    public const string OP_GE = 'ge';

    public const string OP_LT = 'lt';

    public const string OP_LE = 'le';

    public const string OP_AND = 'and';

    public const string OP_OR = 'or';

    /**
     * @var list<string>
     */
    public const array COMPARISON_OPS = [
        self::OP_EQ,
        self::OP_NE,
        self::OP_GT,
        self::OP_GE,
        self::OP_LT,
        self::OP_LE,
    ];

    /**
     * @var list<string>
     */
    public const array BOOLEAN_OPS = [
        self::OP_AND,
        self::OP_OR,
    ];

    public function __construct(
        public string $operator,
        public Node $left,
        public Node $right,
    ) {
        $valid = array_merge(self::COMPARISON_OPS, self::BOOLEAN_OPS);
        if (! in_array($operator, $valid, true)) {
            throw new InvalidArgumentException("Unknown binary operator: {$operator}");
        }
    }

    public function isComparison(): bool
    {
        return in_array($this->operator, self::COMPARISON_OPS, true);
    }

    public function isBoolean(): bool
    {
        return in_array($this->operator, self::BOOLEAN_OPS, true);
    }

    public function accept(NodeVisitor $visitor): mixed
    {
        return $visitor->visitBinaryOp($this);
    }
}
