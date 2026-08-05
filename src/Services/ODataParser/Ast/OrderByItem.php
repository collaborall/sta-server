<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser\Ast;

use InvalidArgumentException;

/**
 * One `<property> [asc|desc]` pair inside an {@see OrderByList}.
 *
 * Spec reference: OGC 15-078r6 § 9.4.5. Direction defaults to `asc` per the
 * OData spec when omitted. The `direction` is normalised to lower-case by
 * the parser, so consumers can pattern-match on `'asc'` / `'desc'` without
 * a case-fold.
 */
final readonly class OrderByItem
{
    public const string ASC = 'asc';

    public const string DESC = 'desc';

    public function __construct(
        public string $property,
        public string $direction = self::ASC,
    ) {
        if ($property === '') {
            throw new InvalidArgumentException('OrderByItem property must be non-empty.');
        }
        if ($direction !== self::ASC && $direction !== self::DESC) {
            throw new InvalidArgumentException("OrderByItem direction must be 'asc' or 'desc', got '{$direction}'.");
        }
    }
}
