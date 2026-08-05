<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Composer\InstalledVersions;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\JsonResponse;
use OutOfBoundsException;
use Throwable;

/**
 * Self-describing health probe for management portals.
 *
 * Implements §1 of `docs/management-api-spec.md`. Exposes a single
 * `GET /v1.1/health` endpoint that runs four runtime checks against the
 * configured pgsql_sta connection and returns the structured shape from
 * spec §1.2 — 200 when healthy, 503 when any check is degraded.
 *
 * Health is mounted **outside** the `sta.read` gate (the StaGate
 * middleware shipped in `docs/integration/` skips the route by name) so
 * a portal can probe the server before any auth context exists for STA
 * entity access. It still passes through the host's `auth_middleware`
 * group entry — unauthenticated callers do not reach this controller
 * unless the host explicitly mounts it outside its auth group. See
 * ADR-0019 for the boot-time-vs-runtime check rationale.
 *
 * The four checks are all read-only (R7 — no DB write side-effects):
 *
 *  - `database` — `SELECT 1` on `pgsql_sta`, bounded by `statement_timeout`.
 *  - `timescaledb_extension` — `pg_extension` lookup for `timescaledb`.
 *  - `postgis_extension` — `pg_extension` lookup for `postgis`.
 *  - `migrations` — compares the package's migration files on disk
 *    against the rows in the `migrations` table.
 *
 * The boot-time `ExtensionGuard` is authoritative — if the extensions
 * are missing at boot the server refuses to register routes. This
 * endpoint is a runtime re-check so a portal sees `503 degraded`
 * rather than connection-refused when the DB or extensions disappear
 * after boot.
 */
final readonly class HealthController
{
    /**
     * Spec §1.3 mandates a 2-second bound on the database check. We
     * enforce it via Postgres' `statement_timeout` session setting so
     * the SELECT 1 is cancelled inside the DB rather than relying on
     * PHP-side wall-clock detection. Connection-level unreachability
     * (host:port not listening) surfaces as a PDO connect exception
     * within the OS-level TCP timeout — fast enough in practice to
     * keep the response under the spec's 500ms p99 target on the
     * common cases (refused / unreachable host).
     */
    private const int DATABASE_TIMEOUT_MS = 2000;

    public function __construct(
        private ConnectionResolverInterface $connections,
    ) {}

    public function __invoke(): JsonResponse
    {
        $checks = [];
        $errors = [];

        $dbResult = $this->checkDatabase();
        $checks['database'] = $dbResult['status'];
        if ($dbResult['error'] !== null) {
            $errors[] = $dbResult['error'];
        }

        // reason: skip extension and migration checks when the database
        // is unreachable — they would all fail the same way and the
        // operator only needs the actionable root cause.
        if ($dbResult['status'] === 'ok') {
            $tsResult = $this->checkExtension('timescaledb');
            $checks['timescaledb_extension'] = $tsResult['status'];
            if ($tsResult['error'] !== null) {
                $errors[] = $tsResult['error'];
            }

            $pgResult = $this->checkExtension('postgis');
            $checks['postgis_extension'] = $pgResult['status'];
            if ($pgResult['error'] !== null) {
                $errors[] = $pgResult['error'];
            }

            $migResult = $this->checkMigrations();
            $checks['migrations'] = $migResult['status'];
            if ($migResult['error'] !== null) {
                $errors[] = $migResult['error'];
            }
        } else {
            // Surface skipped checks so the response shape stays stable
            // and the portal does not have to special-case partial bodies.
            $checks['timescaledb_extension'] = 'unknown';
            $checks['postgis_extension'] = 'unknown';
            $checks['migrations'] = 'unknown';
        }

        $healthy = $errors === [];

        $body = [
            'status' => $healthy ? 'ok' : 'degraded',
            'checked_at' => new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'version' => $this->packageVersion(),
            'checks' => $checks,
        ];

        if (! $healthy) {
            $body['errors'] = $errors;
        }

        return new JsonResponse(
            data: $body,
            status: $healthy ? 200 : 503,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * Run `SELECT 1` against the configured connection. Returns the
     * status string plus an optional human-readable error for the
     * top-level `errors` array.
     *
     * @return array{status: string, error: ?string}
     */
    private function checkDatabase(): array
    {
        $connection = $this->configuredConnection();

        try {
            $start = microtime(true);
            $pdoConnection = $this->connections->connection($connection);
            // reason: scope the statement_timeout to this connection so we
            // don't leak it to subsequent requests sharing the pooled
            // PDO instance. `SET LOCAL` only applies inside a transaction,
            // so we use the session-level `SET` and restore it below.
            $pdoConnection->statement('SET statement_timeout = '.self::DATABASE_TIMEOUT_MS);
            try {
                $pdoConnection->select('SELECT 1');
            } finally {
                // Reset to the role default so we never poison the
                // pooled connection for subsequent unrelated queries.
                $pdoConnection->statement('SET statement_timeout = 0');
            }
            $elapsedMs = (microtime(true) - $start) * 1000;

            if ($elapsedMs > self::DATABASE_TIMEOUT_MS) {
                return [
                    'status' => 'timeout',
                    'error' => "Database health check exceeded {$this->msToString(self::DATABASE_TIMEOUT_MS)}.",
                ];
            }

            return ['status' => 'ok', 'error' => null];
        } catch (Throwable $e) {
            // Postgres raises `canceling statement due to statement timeout`
            // (SQLSTATE 57014) when statement_timeout fires; the message
            // contains the SQLSTATE so callers can branch on it.
            if (str_contains($e->getMessage(), '57014')
                || str_contains(strtolower($e->getMessage()), 'statement timeout')
            ) {
                return [
                    'status' => 'timeout',
                    'error' => "Database health check exceeded {$this->msToString(self::DATABASE_TIMEOUT_MS)}.",
                ];
            }

            return [
                'status' => 'unreachable',
                'error' => "Database connection '{$connection}' is unreachable: {$e->getMessage()}",
            ];
        }
    }

    /**
     * Look up an installed Postgres extension. The boot-time
     * `ExtensionGuard` is authoritative — this check exists for
     * portals that want to see "still installed" rather than
     * trust the boot decision.
     *
     * @return array{status: string, error: ?string}
     */
    private function checkExtension(string $name): array
    {
        $connection = $this->configuredConnection();

        try {
            /** @var array<int, object{extname: string}> $rows */
            $rows = $this->connections->connection($connection)->select(
                'SELECT extname FROM pg_extension WHERE extname = ?',
                [$name],
            );
        } catch (Throwable $e) {
            return [
                'status' => 'missing',
                'error' => "Required Postgres extension '{$name}' could not be verified: {$e->getMessage()}",
            ];
        }

        if ($rows === []) {
            return [
                'status' => 'missing',
                'error' => "Required Postgres extension '{$name}' is not installed.",
            ];
        }

        return ['status' => 'ok', 'error' => null];
    }

    /**
     * Compare the package's on-disk migration files against the
     * `migrations` table. Any file not present in the table is flagged
     * as pending. We deliberately avoid booting `php artisan migrate:
     * status` here — that command parses every loaded migration class
     * (which would reboot the framework's migration repository) and is
     * far slower than the file-vs-table diff needed for a health probe.
     *
     * @return array{status: string, error: ?string}
     */
    private function checkMigrations(): array
    {
        $connection = $this->configuredConnection();

        try {
            $directory = $this->migrationsDirectory();
            $files = glob($directory.DIRECTORY_SEPARATOR.'*.php');
            if ($files === false) {
                return [
                    'status' => 'ok',
                    'error' => null,
                ];
            }

            $expected = [];
            foreach ($files as $file) {
                $expected[] = basename($file, '.php');
            }
            sort($expected);

            /** @var array<int, object{migration: string}> $rows */
            $rows = $this->connections->connection($connection)->select(
                'SELECT migration FROM migrations',
            );
            $applied = array_map(static fn (object $row): string => (string) $row->migration, $rows);

            $pending = array_values(array_diff($expected, $applied));

            if ($pending === []) {
                return ['status' => 'ok', 'error' => null];
            }

            return [
                'status' => 'pending: '.$pending[0],
                'error' => count($pending) === 1
                    ? "Pending migration: {$pending[0]}"
                    : count($pending).' pending migrations starting with '.$pending[0],
            ];
        } catch (Throwable $e) {
            return [
                'status' => 'pending: <unknown>',
                'error' => "Unable to verify migration state: {$e->getMessage()}",
            ];
        }
    }

    private function configuredConnection(): string
    {
        $value = config('sensorthings.connection', 'pgsql_sta');

        return is_string($value) && $value !== '' ? $value : 'pgsql_sta';
    }

    private function migrationsDirectory(): string
    {
        return dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations';
    }

    /**
     * Resolve the package version for inclusion in the health body.
     * Falls back to `0.0.0-dev` when the package is loaded outside a
     * composer install context (e.g. PHAR build) — the response shape
     * stays stable so portal-side parsing does not break.
     */
    private function packageVersion(): string
    {
        try {
            $version = InstalledVersions::getPrettyVersion('collaborall/testbed-sensordata-server');

            return $version ?? '0.0.0-dev';
        } catch (OutOfBoundsException) {
            return '0.0.0-dev';
        }
    }

    private function msToString(int $milliseconds): string
    {
        return number_format($milliseconds / 1000, 1).'s';
    }
}
