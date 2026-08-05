<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use Throwable;

/**
 * HTTP 403 — the authenticated principal is not permitted to perform the
 * requested action.
 *
 * Maps to the OGC error envelope with code STA-403 per OGC-COMPLIANCE.md
 * (RULES.md R4.4). The `target` field carries the gate ability that was
 * denied (e.g. `sta.write`) so operators can correlate the failure with the
 * host application's authorization policy. The package itself does not own
 * authentication or RBAC — those live in the host (ant-backend) — but the
 * staged integration middleware (`docs/integration/ant-backend/.../StaGate`)
 * throws this exception so 403 responses go through the package renderer
 * and the OGC envelope is preserved at the host-app boundary.
 *
 * OGC 15-078r6 § 9.3.4 — error response envelope.
 */
final class ForbiddenException extends StaException
{
    public static function forGate(string $ability, ?Throwable $previous = null): self
    {
        return new self(
            message: "Forbidden: missing ability {$ability}.",
            errorCode: 'STA-403',
            httpStatus: 403,
            target: $ability,
            previous: $previous,
        );
    }
}
