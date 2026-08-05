<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `historical_locations` table on pgsql_sta.
 *
 * OGC 15-078r6 § 8.2.3 — HistoricalLocation captures the moment at which a
 * Thing's Locations changed. Mutating the Thing↔Location association
 * (attach/detach/sync) inserts a row here with the trigger timestamp; the
 * snapshot of Locations associated at that instant lives in the pivot
 * `historical_location_locations` (next migration in the 000301 slot).
 *
 * Required columns per the spec:
 *   - thing_id  — FK to `things`, cascade on parent delete
 *   - time      — TIMESTAMPTZ, instant of the mutation
 *
 * The composite index on `(thing_id, time DESC)` backs the dominant access
 * pattern — "history of Thing N, newest first" — at `Things(N)/HistoricalLocations`.
 *
 * The migration is forward-only; existing Things have no history (epic risk
 * note + ADR-0009).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('historical_locations', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('thing_id');
            $table->timestampTz('time');
            $table->timestampsTz();

            $table->foreign('thing_id')
                ->references('id')->on('things')
                ->cascadeOnDelete();

            $table->index(['thing_id', 'time'], 'historical_locations_thing_id_time_index');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('historical_locations');
    }
};
