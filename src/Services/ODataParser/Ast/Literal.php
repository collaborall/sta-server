<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use Collaborall\TestbedSensordataServer\Services\ODataParser\NodeVisitor;
use DateTimeImmutable;

/**
 * Literal value in an OData `$filter` expression.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.1 (operand grammar). The lexer
 * recognises string, integer, decimal, datetime, boolean and null literals;
 * the parser wraps them in this node and the visitor binds the typed PHP
 * value to the query builder as a parameter.
 */
final readonly class Literal extends Node
{
    public function __construct(
        public LiteralType $type,
        public string|int|float|bool|DateTimeImmutable|null $value,
        public string $raw,
    ) {}

    public function accept(NodeVisitor $visitor): mixed
    {
        return $visitor->visitLiteral($this);
    }
}
