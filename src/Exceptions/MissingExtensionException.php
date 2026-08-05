<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

/**
 * Thrown when ExtensionGuard finds the configured Postgres connection lacks
 * one or more required extensions (timescaledb, postgis).
 *
 * The message is operator-facing: it lists the missing extensions and the
 * SQL needed to install each one.
 */
final class MissingExtensionException extends StaException
{
    /**
     * @param array<int, string> $missing
     */
    public static function forConnection(string $connection, array $missing): self
    {
        $list = implode(', ', $missing);
        $sql = implode("\n", array_map(
            static fn (string $ext): string => sprintf('  CREATE EXTENSION IF NOT EXISTS %s;', $ext),
            $missing,
        ));

        $message = <<<MSG
            SensorThings API cannot boot: the '{$connection}' Postgres connection is missing the following extension(s): {$list}.
            Install them by running the SQL below against the database as a superuser:

            {$sql}
            MSG;

        return new self(
            message: $message,
            errorCode: 'STA-503-EXT',
            httpStatus: 503,
            target: $connection,
        );
    }

    public static function forUnreachableConnection(string $connection, string $reason): self
    {
        return new self(
            message: "SensorThings API cannot reach the '{$connection}' Postgres connection: {$reason}",
            errorCode: 'STA-503-DB',
            httpStatus: 503,
            target: $connection,
        );
    }
}
