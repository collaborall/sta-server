<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use Throwable;

/**
 * HTTP 502 — the connector-admin proxy could not obtain a usable response
 * from the upstream connector.
 *
 * The {@see ConnectorProxyController} forwards portal reads to an on-prem
 * STA Connector's `/admin/*` surface. When the connector itself answers (any
 * status, including non-2xx), that response is relayed verbatim so the portal
 * sees the connector's own status + error envelope. This exception is raised
 * only when the proxy could not get an answer at all, with two `target`
 * values so the portal can tell the failure modes apart:
 *
 *   - `transport` — the connector was unreachable (DNS / connect / read
 *     timeout / TLS), so there is no upstream status at all.
 *   - `config` — the connector exists in the registry but its `admin_token`
 *     is not configured, so the proxy cannot authenticate a gated route.
 *
 * Maps to the OGC error envelope with code STA-502-CONNECTOR. The admin token
 * is never included in the message or target (the token must never leak).
 */
final class ConnectorProxyException extends StaException
{
    private const string ERROR_CODE = 'STA-502-CONNECTOR';

    /**
     * The connector could not be reached at all (connect/read timeout, DNS,
     * TLS, refused). No upstream status exists; `target` is `transport`.
     */
    public static function transport(string $connectorId, ?Throwable $previous = null): self
    {
        return new self(
            message: "Connector '{$connectorId}' is unreachable.",
            errorCode: self::ERROR_CODE,
            httpStatus: 502,
            target: 'transport',
            previous: $previous,
        );
    }

    /**
     * The connector is registered but its `admin_token` is not configured, so
     * a gated `/admin/*` route cannot be authenticated. `target` is `config`.
     */
    public static function missingToken(string $connectorId): self
    {
        return new self(
            message: "Connector '{$connectorId}' has no admin token configured on the server.",
            errorCode: self::ERROR_CODE,
            httpStatus: 502,
            target: 'config',
        );
    }
}
