<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

/**
 * Tag for the typed value carried by a {@see Literal} AST node.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.1 — `$filter` literal types are
 * string (single-quoted), integer, decimal, ISO 8601 datetime, boolean
 * (`true` / `false`) and `null`.
 */
enum LiteralType: string
{
    case StringT = 'string';
    case IntegerT = 'integer';
    case DecimalT = 'decimal';
    case DateTimeT = 'datetime';
    case BoolT = 'bool';
    case NullT = 'null';
}
