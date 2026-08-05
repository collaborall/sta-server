<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use Throwable;

/**
 * HTTP 404 — the requested entity does not exist.
 *
 * Maps to the OGC error envelope with code STA-404 per OGC-COMPLIANCE.md.
 * The `target` field carries the offending resource path (e.g. `Things(7)`)
 * so callers can correlate the failure with their request.
 */
final class NotFoundException extends StaException
{
    public static function forEntity(string $entitySet, int $id, ?Throwable $previous = null): self
    {
        return new self(
            message: "{$entitySet}({$id}) was not found.",
            errorCode: 'STA-404',
            httpStatus: 404,
            target: "{$entitySet}({$id})",
            previous: $previous,
        );
    }

    /**
     * The connector-admin proxy was asked for a `connectorId` that is not in
     * the `sensorthings.connectors` registry (or whose `base_url` is not
     * configured). From the portal's perspective the connector is simply not
     * reachable through this server, so it is a 404 rather than a 502.
     */
    public static function forConnector(string $connectorId): self
    {
        return new self(
            message: "Connector '{$connectorId}' is not configured on this server.",
            errorCode: 'STA-404',
            httpStatus: 404,
            target: "connectors/{$connectorId}",
        );
    }
}
