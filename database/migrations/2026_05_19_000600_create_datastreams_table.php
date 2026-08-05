<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `datastreams` table on the dedicated pgsql_sta connection.
 *
 * OGC 15-078r6 § 8.2.4 — Datastream entity. Datastream is the relational
 * pivot connecting Thing × Sensor × ObservedProperty; without Datastream the
 * Observation row in STA-008 has nowhere to land.
 *
 * Columns:
 *   - name                  (required string)
 *   - description           (required string per OGC § 8.2.4)
 *   - unit_of_measurement   (required JSONB Map of {name, symbol, definition})
 *   - observation_type      (required URI from the OGC OM hierarchy — enum
 *                            registry locked in Support\ObservationTypes)
 *   - observed_area         (nullable PostGIS geometry, GIST-indexed) — per
 *                            OGC § 8.2.4 a derived bounding shape of the
 *                            Datastream's Locations. v1 accepts a client-
 *                            supplied polygon; the auto-derivation is
 *                            deferred to a follow-up ticket.
 *   - properties            (optional JSON Map of free-form metadata)
 *   - thing_id              (FK to things.id, ON DELETE RESTRICT — orphaning
 *                            a Datastream is bad per OGC)
 *   - sensor_id             (FK to sensors.id, ON DELETE RESTRICT)
 *   - observed_property_id  (FK to observed_properties.id, ON DELETE RESTRICT)
 *
 * The derived `phenomenonTime` and `resultTime` fields per OGC § 8.2.4 are
 * **not** stored on this table (ADR-0010, Option A — subquery on read).
 * STA-008's Observations hypertable becomes the single source of truth for
 * those intervals; the Datastream resource emits `null` for both until then.
 *
 * Composite indexes on `(thing_id, id)`, `(sensor_id, id)` and
 * `(observed_property_id, id)` back the dominant access pattern of the
 * three nested-path routes (`Things({id})/Datastreams` etc.).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('datastreams', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->text('description');
            $table->jsonb('unit_of_measurement');
            $table->string('observation_type', 512);
            $table->jsonb('properties')->default('{}')->nullable();

            $table->unsignedBigInteger('thing_id');
            $table->unsignedBigInteger('sensor_id');
            $table->unsignedBigInteger('observed_property_id');

            $table->timestampsTz();

            $table->foreign('thing_id')
                ->references('id')->on('things')
                ->restrictOnDelete();
            $table->foreign('sensor_id')
                ->references('id')->on('sensors')
                ->restrictOnDelete();
            $table->foreign('observed_property_id')
                ->references('id')->on('observed_properties')
                ->restrictOnDelete();

            $table->index(['thing_id', 'id'], 'datastreams_thing_id_id_index');
            $table->index(['sensor_id', 'id'], 'datastreams_sensor_id_id_index');
            $table->index(['observed_property_id', 'id'], 'datastreams_op_id_id_index');
        });

        // reason: Schema::create's Blueprint has no native PostGIS column type,
        // so the geometry column is added with raw DDL after the table exists.
        // Mirrors the Locations.location pattern from STA-003 (ADR-0007).
        DB::connection($this->connection)->statement(
            'ALTER TABLE datastreams ADD COLUMN observed_area geometry(Geometry, 4326) NULL',
        );

        DB::connection($this->connection)->statement(
            'CREATE INDEX datastreams_observed_area_gix ON datastreams USING GIST (observed_area)',
        );
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('datastreams');
    }
};
