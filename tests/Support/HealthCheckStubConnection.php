<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Support;

use Closure;
use Generator;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Override;
use RuntimeException;

/**
 * Test-only Connection wrapper used by `Feature/Health/HealthTest.php`.
 *
 * Delegates every `ConnectionInterface` method to a real connection,
 * except for two narrow probes the HealthController issues:
 *
 *  - `SELECT extname FROM pg_extension WHERE extname = ?` — when
 *    `$missingExtensionName` matches the bound value, returns the
 *    empty set so the controller reports `missing`. Other extensions
 *    fall through to the real connection.
 *  - `SELECT migration FROM migrations` — when
 *    `$migrationsToHide` is non-empty, the listed migration names are
 *    stripped from the returned rows so the controller's file-vs-table
 *    diff sees them as pending.
 *
 * This lets us test the controller's 503 branches without leaving the
 * integration DB in a partial state. Physically `DROP EXTENSION
 * timescaledb CASCADE`-ing and re-creating the extension is rejected by
 * Postgres on a backend that already loaded the earlier version, and
 * the hypertable migration is not idempotent — both routes leave the
 * suite unable to recover.
 *
 * Lives in tests/Support so it picks up the existing PSR-4 autoload
 * entry (`Collaborall\TestbedSensordataServer\Tests\` → `tests/`).
 */
final readonly class HealthCheckStubConnection implements ConnectionInterface
{
    /**
     * @param list<string> $migrationsToHide Names removed from the
     *                                       `SELECT migration FROM migrations`
     *                                       result set so the controller
     *                                       sees them as pending.
     * @param ?string $throwOnExtensionLookup When non-null, the
     *                                        extension-presence probe raises
     *                                        a RuntimeException carrying this
     *                                        message. Used to exercise the
     *                                        controller's Throwable branch
     *                                        on the extension check.
     * @param ?string $throwOnMigrationsLookup Same shape, for the
     *                                         migrations diff probe.
     * @param ?string $throwOnSelectOne When non-null, `SELECT 1` raises
     *                                  a RuntimeException carrying
     *                                  this message — used to drive
     *                                  the timeout branch when the
     *                                  message includes SQLSTATE
     *                                  57014.
     */
    public function __construct(
        private ConnectionInterface $delegate,
        private string $missingExtensionName = '',
        private array $migrationsToHide = [],
        private ?string $throwOnExtensionLookup = null,
        private ?string $throwOnMigrationsLookup = null,
        private ?string $throwOnSelectOne = null,
    ) {}

    /**
     * Intercept the package's extension-presence and migrations probes.
     *
     * @param array<int|string, mixed> $bindings
     * @return array<int, mixed>
     */
    #[Override]
    public function select($query, $bindings = [], $useReadPdo = true): array
    {
        $queryText = (string) $query;

        if ($this->throwOnSelectOne !== null && trim($queryText) === 'SELECT 1') {
            throw new RuntimeException($this->throwOnSelectOne);
        }

        if (str_contains($queryText, 'pg_extension WHERE extname = ?')) {
            if ($this->throwOnExtensionLookup !== null) {
                throw new RuntimeException($this->throwOnExtensionLookup);
            }
            if (
                $this->missingExtensionName !== ''
                && ($bindings[0] ?? null) === $this->missingExtensionName
            ) {
                return [];
            }
        }

        if (str_contains($queryText, 'SELECT migration FROM migrations')) {
            if ($this->throwOnMigrationsLookup !== null) {
                throw new RuntimeException($this->throwOnMigrationsLookup);
            }
            if ($this->migrationsToHide !== []) {
                $rows = $this->delegate->select($query, $bindings, $useReadPdo);

                return array_values(array_filter($rows, function (mixed $row): bool {
                    if (! is_object($row) || ! property_exists($row, 'migration')) {
                        return true;
                    }

                    /** @var object{migration: string} $row */
                    return ! in_array($row->migration, $this->migrationsToHide, true);
                }));
            }
        }

        /** @var array<int, mixed> $rows */
        $rows = $this->delegate->select($query, $bindings, $useReadPdo);

        return $rows;
    }

    /**
     * @param array<int|string, mixed> $bindings
     * @return mixed
     */
    #[Override]
    public function selectOne($query, $bindings = [], $useReadPdo = true)
    {
        return $this->delegate->selectOne($query, $bindings, $useReadPdo);
    }

    /**
     * @param array<int|string, mixed> $bindings
     * @return mixed
     */
    #[Override]
    public function scalar($query, $bindings = [], $useReadPdo = true)
    {
        return $this->delegate->scalar($query, $bindings, $useReadPdo);
    }

    #[Override]
    public function table($table, $as = null): Builder
    {
        return $this->delegate->table($table, $as);
    }

    #[Override]
    public function raw($value): Expression
    {
        return $this->delegate->raw($value);
    }

    /**
     * @param array<int|string, mixed> $bindings
     * @return Generator<mixed>
     */
    #[Override]
    public function cursor($query, $bindings = [], $useReadPdo = true): Generator
    {
        yield from $this->delegate->cursor($query, $bindings, $useReadPdo);
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    #[Override]
    public function insert($query, $bindings = []): bool
    {
        return $this->delegate->insert($query, $bindings);
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    #[Override]
    public function update($query, $bindings = []): int
    {
        return $this->delegate->update($query, $bindings);
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    #[Override]
    public function delete($query, $bindings = []): int
    {
        return $this->delegate->delete($query, $bindings);
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    #[Override]
    public function statement($query, $bindings = []): bool
    {
        return $this->delegate->statement($query, $bindings);
    }

    /**
     * @param array<int|string, mixed> $bindings
     */
    #[Override]
    public function affectingStatement($query, $bindings = []): int
    {
        return $this->delegate->affectingStatement($query, $bindings);
    }

    #[Override]
    public function unprepared($query): bool
    {
        return $this->delegate->unprepared($query);
    }

    /**
     * @param array<int|string, mixed> $bindings
     * @return array<int|string, mixed>
     */
    #[Override]
    public function prepareBindings(array $bindings): array
    {
        return $this->delegate->prepareBindings($bindings);
    }

    /**
     * @return mixed
     */
    #[Override]
    public function transaction(Closure $callback, $attempts = 1)
    {
        return $this->delegate->transaction($callback, $attempts);
    }

    #[Override]
    public function beginTransaction(): void
    {
        $this->delegate->beginTransaction();
    }

    #[Override]
    public function commit(): void
    {
        $this->delegate->commit();
    }

    #[Override]
    public function rollBack(): void
    {
        $this->delegate->rollBack();
    }

    #[Override]
    public function transactionLevel(): int
    {
        return $this->delegate->transactionLevel();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[Override]
    public function pretend(Closure $callback): array
    {
        /** @var array<int, array<string, mixed>> $log */
        $log = $this->delegate->pretend($callback);

        return $log;
    }

    #[Override]
    public function getDatabaseName(): string
    {
        return $this->delegate->getDatabaseName();
    }
}
