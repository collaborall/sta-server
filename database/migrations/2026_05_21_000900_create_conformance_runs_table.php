<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `conformance_runs` table on the dedicated pgsql_sta connection.
 *
 * Implements §3.4 of `docs/management-api-spec.md` (STA-043). Backs the HTTP
 * wrapper around the ADR-0016 sta:conformance CLI runner: each `POST
 * /v1.1/conformance/runs` inserts one queued row; the RunConformanceJob
 * advances `status` and persists the run results so a portal can poll
 * `GET /v1.1/conformance/runs/{id}` without SSH-ing to the server host.
 *
 * Schema choices:
 *   - UUID PK (TEXT) — opaque, distributed-safe, portal-friendly identifier
 *     (ADR-0018). Avoids leaking a sequence the portal could enumerate.
 *   - JSONB for summary / scenarios / oracle_diff — matches the existing
 *     pgsql_sta convention (properties, parameters, result on observations).
 *   - status TEXT (not an enum type) — Postgres enum types complicate
 *     schema evolution. We constrain values in the model.
 *   - Partial index on status for non-terminal states — keeps the queue-
 *     watching portal poll cheap regardless of how many completed rows
 *     accumulate before the prune runs.
 *   - Indexes on queued_at DESC and finished_at DESC — feeds the most-
 *     recent-first list endpoint and the retention prune respectively.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('conformance_runs', function (Blueprint $table): void {
            // reason: UUID is held as TEXT to avoid binding the package
            // to a specific Postgres UUID library. The model assigns the
            // value on `creating` so the column is non-nullable.
            $table->text('id')->primary();
            $table->text('status');
            $table->timestampTz('queued_at');
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->integer('duration_ms')->nullable();
            $table->text('overall')->nullable();
            $table->jsonb('summary')->nullable();
            $table->jsonb('scenarios')->nullable();
            $table->text('oracle_url')->nullable();
            $table->jsonb('oracle_diff')->nullable();
            $table->text('report_path')->nullable();
            $table->timestampsTz();
        });

        // Indexes — partial on non-terminal status for cheap "is anything
        // running?" probes; descending timestamps for the list endpoint
        // and the retention prune.
        Schema::connection($this->connection)->table('conformance_runs', function (Blueprint $table): void {
            $table->index(['queued_at'], 'conformance_runs_queued_at_idx');
            $table->index(['finished_at'], 'conformance_runs_finished_at_idx');
        });

        // reason: the partial index can only be declared via raw SQL because
        // Blueprint::index() does not expose Postgres's `WHERE` clause.
        // Parameter-binding is irrelevant — the predicate carries no user
        // input, only fixed status labels (R5).
        Schema::connection($this->connection)
            ->getConnection()
            ->statement(
                'CREATE INDEX conformance_runs_active_status_idx '
                .'ON conformance_runs (status) '
                ."WHERE status IN ('queued', 'running')"
            );
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('conformance_runs');
    }
};
