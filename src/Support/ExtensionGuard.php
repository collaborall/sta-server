<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Support;

use Collaborall\TestbedSensordataServer\Exceptions\MissingExtensionException;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Boot-time assertion that the configured pgsql_sta connection has the
 * Postgres extensions the package depends on.
 *
 * RULES.md R3.2 — failing fast prevents confusing runtime errors deep inside
 * controllers when a deployment forgot CREATE EXTENSION timescaledb;
 */
final readonly class ExtensionGuard implements AssertsExtensions
{
    public function __construct(
        private DatabaseManager $db,
    ) {}

    /**
     * @throws MissingExtensionException when one or more required extensions
     *                                   are missing from the connection.
     */
    public function assert(): void
    {
        $connection = $this->configuredConnectionName();
        $required = $this->requiredExtensions();

        if ($required === []) {
            return;
        }

        $missing = $this->missingExtensions($this->db->connection($connection), $required);

        if ($missing !== []) {
            throw MissingExtensionException::forConnection($connection, $missing);
        }
    }

    private function configuredConnectionName(): string
    {
        $value = config('sensorthings.connection', 'pgsql_sta');

        return is_string($value) ? $value : 'pgsql_sta';
    }

    /**
     * @return array<int, string>
     */
    private function requiredExtensions(): array
    {
        $value = config('sensorthings.extensions_required', []);

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(
            $value,
            static fn (mixed $item): bool => is_string($item) && $item !== '',
        ));
    }

    /**
     * @param array<int, string> $required
     * @return array<int, string>
     */
    private function missingExtensions(ConnectionInterface $connection, array $required): array
    {
        try {
            /** @var array<int, object{extname: string}> $rows */
            $rows = $connection->select(
                'SELECT extname FROM pg_extension WHERE extname = ANY (?::text[])',
                ['{'.implode(',', $required).'}'],
            );
        } catch (Throwable $e) {
            // Connection unreachable — surface every extension as missing so
            // the operator sees the actionable message rather than a PDO
            // exception bubbling up untranslated.
            throw MissingExtensionException::forUnreachableConnection(
                $this->configuredConnectionName(),
                $e->getMessage(),
            );
        }

        $present = array_map(static fn (object $row): string => (string) $row->extname, $rows);

        return array_values(array_diff($required, $present));
    }
}
