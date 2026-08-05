<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use Throwable;

/**
 * HTTP 500 — catch-all envelope for any Throwable that escapes the package's
 * own typed exceptions (`PDOException`, `RuntimeException`, network errors,
 * etc.). Maps to the OGC error envelope with code STA-500-UNEXPECTED so every
 * non-2xx response from the package carries the same shape (RULES.md R4.4).
 *
 * The factory takes a debug flag so the production response stays generic
 * while local / staging instances with `APP_DEBUG=true` can surface the
 * triggering class + message + line for operator debugging. Stack traces are
 * deliberately omitted from the envelope (they would leak internal paths and
 * code structure to clients).
 */
final class UnexpectedException extends StaException
{
    public static function fromThrowable(Throwable $previous, bool $debug): self
    {
        $message = $debug
            ? sprintf(
                '%s: %s (at %s:%d)',
                $previous::class,
                $previous->getMessage(),
                $previous->getFile(),
                $previous->getLine(),
            )
            : 'An unexpected server error occurred.';

        return new self(
            message: $message,
            errorCode: 'STA-500-UNEXPECTED',
            httpStatus: 500,
            target: null,
            previous: $previous,
        );
    }
}
