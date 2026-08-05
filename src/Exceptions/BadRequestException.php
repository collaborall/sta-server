<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use Throwable;

/**
 * HTTP 400 — malformed request (invalid query option, malformed id syntax,
 * malformed body). Maps to the OGC error envelope with code STA-400.
 */
final class BadRequestException extends StaException
{
    public static function invalidQuery(string $message, ?string $target = null, ?Throwable $previous = null): self
    {
        return new self(
            message: $message,
            errorCode: 'STA-400',
            httpStatus: 400,
            target: $target,
            previous: $previous,
        );
    }
}
