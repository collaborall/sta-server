<?php

declare(strict_types=1);

namespace App\Modules\SensorThings\Exceptions;

use Collaborall\TestbedSensordataServer\Exceptions\StaException;

/**
 * HTTP 401 — a write reached the server without a valid bearer token.
 *
 * Extends the package's StaException so the response goes through the
 * package renderer and keeps the OGC error envelope (code STA-401). Laravel's
 * own AuthenticationException is avoided on purpose: for a request that does
 * not send `Accept: application/json` it redirects to a `login` route this
 * host does not have.
 */
final class UnauthenticatedException extends StaException
{
    public static function forGate(string $ability): self
    {
        return new self(
            message: "Unauthenticated: a bearer token with ability {$ability} is required.",
            errorCode: 'STA-401',
            httpStatus: 401,
            target: $ability,
        );
    }
}
