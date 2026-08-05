<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Support;

use Collaborall\TestbedSensordataServer\Exceptions\MissingExtensionException;

/**
 * Contract for the boot-time Postgres extension check (RULES.md R3.2).
 *
 * Extracted as an interface so the production ExtensionGuard can stay final
 * while feature tests bind a stub implementation that does not require a real
 * database connection.
 */
interface AssertsExtensions
{
    /**
     * @throws MissingExtensionException when one or more required extensions
     *                                   are missing from the connection.
     */
    public function assert(): void;
}
