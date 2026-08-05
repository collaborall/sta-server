<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `observations` table on the dedicated pgsql_sta connection as
 * a TimescaleDB hypertable.
 *
 * OGC 15-078r6 § 8.2.7 — Observation entity. The highest-volume entity in
 * the API; designed around TimescaleDB from day one. ADR-0011 documents the
 * hypertable design (1-day chunks, partition key = `phenomenon_time`,
 * composite PK `(id, phenomenon_time)`, composite index
 * `(datastream_id, phenomenon_time DESC)` to back the dominant query path).
 *
 * Columns per OGC § 8.2.7:
 *   - id                       BIGINT (sequence-backed)
 *   - datastream_id            FK → datastreams.id  (ON DELETE RESTRICT)
 *   - phenomenon_time          TIMESTAMPTZ NOT NULL (partition column)
 *   - result_time              TIMESTAMPTZ NULLABLE
 *   - result                   JSONB NOT NULL  (free-form per OMS — number,
 *                              string, vector, complex; we never cast it at
 *                              the Eloquent layer per ADR-0011, decision #4)
 *   - result_quality           JSONB NULLABLE  (OGC Map)
 *   - parameters               JSONB NULLABLE  (OGC Map)
 *   - feature_of_interest_id   FK → features_of_interest.id (ON DELETE RESTRICT)
 *
 * Hypertable creation runs after the table exists; sequence + DEFAULT
 * wiring runs after the hypertable conversion. Both are migration-time DDL
 * which is sanctioned by RULES.md R3.5 (the R3.6 prohibition applies to
 * request-time DDL only).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('observations', function (Blueprint $table): void {
            // reason: `id` is plain BIGINT (not bigIncrements) because
            // TimescaleDB rejects altering a SERIAL into a hypertable cleanly
            // — we attach the sequence + DEFAULT after create_hypertable so
            // the column stays simple BIGINT during the hypertable conversion.
            $table->bigInteger('id');
            $table->unsignedBigInteger('datastream_id');
            $table->timestampTz('phenomenon_time');
            $table->timestampTz('result_time')->nullable();
            $table->jsonb('result');
            $table->jsonb('result_quality')->nullable();
            $table->jsonb('parameters')->nullable();
            $table->unsignedBigInteger('feature_of_interest_id');
            $table->timestampsTz();

            // reason: TimescaleDB requires the partition column to be part of
            // every unique constraint, including the primary key. The composite
            // PK `(id, phenomenon_time)` is the spec-allowed shape for a
            // partitioned table; `id` remains unique on its own because the
            // sequence attached below never reuses values.
            $table->primary(['id', 'phenomenon_time']);

            $table->foreign('datastream_id')
                ->references('id')->on('datastreams')
                ->restrictOnDelete();
            $table->foreign('feature_of_interest_id')
                ->references('id')->on('features_of_interest')
                ->restrictOnDelete();
        });

        // reason: convert the table into a TimescaleDB hypertable partitioned
        // by `phenomenon_time` with a 1-day chunk interval (testbed-appropriate
        // per ADR-0011). `if_not_exists => TRUE` makes the migration idempotent
        // against re-running on a partially-migrated database.
        DB::connection($this->connection)->statement(
            "SELECT create_hypertable('observations', 'phenomenon_time', chunk_time_interval => INTERVAL '1 day', if_not_exists => TRUE)",
        );

        // reason: composite index for the dominant access pattern — a single
        // Datastream's Observations ordered by time. DESC matches the typical
        // "latest first" client query and TimescaleDB chunk-pruning logic.
        DB::connection($this->connection)->statement(
            'CREATE INDEX IF NOT EXISTS observations_datastream_phenomenon_time_idx ON observations (datastream_id, phenomenon_time DESC)',
        );

        // reason: attach the sequence after create_hypertable so the hypertable
        // conversion sees a plain BIGINT column. The sequence is OWNED BY the
        // column so a DROP TABLE cascades to it.
        DB::connection($this->connection)->statement('CREATE SEQUENCE IF NOT EXISTS observations_id_seq');
        DB::connection($this->connection)->statement(
            "ALTER TABLE observations ALTER COLUMN id SET DEFAULT nextval('observations_id_seq')",
        );
        DB::connection($this->connection)->statement(
            'ALTER SEQUENCE observations_id_seq OWNED BY observations.id',
        );
    }

    public function down(): void
    {
        // reason: dropping the underlying table also drops the TimescaleDB
        // hypertable definition and its chunks. The sequence is owned by the
        // column and goes with it.
        Schema::connection($this->connection)->dropIfExists('observations');
    }
};
