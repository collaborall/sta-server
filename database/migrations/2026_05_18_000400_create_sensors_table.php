<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `sensors` table on the dedicated pgsql_sta connection.
 *
 * OGC 15-078r6 § 8.2.5 — Sensor entity. Holds five OGC properties:
 *   - name          (required string)
 *   - description   (required string per OGC)
 *   - encodingType  (required MIME — registry locked in SensorEncodings)
 *   - metadata      (required free-form text — either inline content or URL)
 *   - properties    (optional JSON Map of free-form metadata)
 *
 * Sensor has no foreign keys of its own; Datastream (STA-005) references it.
 * `metadata` is TEXT because the OGC examples include both short URLs and
 * inline SensorML/PDF snippets — TEXT has no functional upper bound in
 * Postgres beyond the row-level limit.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('sensors', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->text('description');
            $table->string('encoding_type', 255);
            $table->text('metadata');
            $table->jsonb('properties')->default('{}')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('sensors');
    }
};
