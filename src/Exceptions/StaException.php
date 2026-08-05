<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Base type for every exception the package surfaces to HTTP callers.
 *
 * Rendered through StaExceptionRenderer into the OGC error envelope defined
 * in OGC-COMPLIANCE.md (RULES.md R4.4).
 */
abstract class StaException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly string $errorCode,
        private readonly int $httpStatus,
        private readonly ?string $target = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function target(): ?string
    {
        return $this->target;
    }
}
