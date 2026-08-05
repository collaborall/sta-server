<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\BinaryOp;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\FunctionCall;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\GeoLiteral;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Literal;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\PropertyRef;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\UnaryOp;

/**
 * Visitor contract for walking the OData `$filter` AST.
 *
 * Concrete visitors translate the AST into something useful — the
 * `QueryBuilderVisitor` ships in STA-010a and emits parameter-bound
 * Eloquent calls. Future visitors (e.g. an explain/debug visitor) implement
 * the same methods. Method-per-node-type is preferred over a single
 * `visit(Node)` because it keeps the AST node ↔ handler mapping
 * statically checkable by PHPStan.
 */
interface NodeVisitor
{
    public function visitBinaryOp(BinaryOp $node): mixed;

    public function visitUnaryOp(UnaryOp $node): mixed;

    public function visitPropertyRef(PropertyRef $node): mixed;

    public function visitLiteral(Literal $node): mixed;

    public function visitFunctionCall(FunctionCall $node): mixed;

    public function visitGeoLiteral(GeoLiteral $node): mixed;
}
