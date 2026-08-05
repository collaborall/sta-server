<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * STA-043 — verifies the `2026_05_21_000900_create_conformance_runs_table`
 * migration is reversible (RULES.md R9.2). The partial index + JSONB
 * columns are the load-bearing pieces — a botched down() that left the
 * partial index orphaned would surface here as a "relation already
 * exists" on the re-migrate.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql is required for the migration round-trip test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
});

it('survives forward → rollback → forward without state drift', function (): void {
    expect(Schema::connection('pgsql_sta')->hasTable('conformance_runs'))->toBeTrue();

    // Rollback the conformance_runs migration specifically (other migrations
    // may have been added after it, so --step 1 is not reliable). The package
    // migrations live outside Testbench's app root, so pass an absolute path
    // with --realpath rather than a base_path-relative one.
    $migration = dirname(__DIR__, 4)
        .'/database/migrations/2026_05_21_000900_create_conformance_runs_table.php';
    $this->artisan('migrate:rollback', [
        '--database' => 'pgsql_sta',
        '--path' => $migration,
        '--realpath' => true,
    ])->run();
    expect(Schema::connection('pgsql_sta')->hasTable('conformance_runs'))->toBeFalse();

    // Re-migrate. The partial index DDL would error here if down()
    // forgot to drop it (the index is bound to the table; dropping
    // the table drops the index transitively, so the re-migrate
    // CREATE INDEX must succeed.)
    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    expect(Schema::connection('pgsql_sta')->hasTable('conformance_runs'))->toBeTrue();

    // Verify the partial index is recreated.
    /** @var object{indexdef: string}|null $row */
    $row = DB::connection('pgsql_sta')->selectOne(
        "SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND indexname = 'conformance_runs_active_status_idx'"
    );
    expect($row)->not->toBeNull();
    /** @var object{indexdef: string} $row */
    // reason: Postgres rewrites the `status IN (...)` predicate to the
    // canonical `status = ANY (ARRAY[...])` form. We assert membership
    // of both 'queued' and 'running' rather than the exact clause text
    // — outer parenthesisation drifts across Postgres versions.
    expect($row->indexdef)->toContain('status = ANY');
    expect($row->indexdef)->toContain("'queued'");
    expect($row->indexdef)->toContain("'running'");
})->group('integration');
