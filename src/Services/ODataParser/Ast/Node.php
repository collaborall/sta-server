<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use Collaborall\TestbedSensordataServer\Services\ODataParser\NodeVisitor;

/**
 * Abstract base for every node in the OData `$filter` AST.
 *
 * Implements the visitor pattern documented in ADR-0013. The concrete
 * subclasses (`BinaryOp`, `UnaryOp`, `PropertyRef`, `Literal`) are kept
 * deliberately small — each carries only the data the visitor needs to emit
 * a parameter-bound query builder call.
 */
abstract readonly class Node
{
    abstract public function accept(NodeVisitor $visitor): mixed;
}
