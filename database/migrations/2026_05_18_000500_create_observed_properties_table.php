<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `observed_properties` table on the dedicated pgsql_sta connection.
 *
 * OGC 15-078r6 § 8.2.6 — ObservedProperty entity. Holds four OGC properties:
 *   - name         (required string)
 *   - definition   (required URI pointing at a controlled vocabulary entry —
 *                   typically a QUDT, IFC4 or comparable canonical URL)
 *   - description  (required string per OGC)
 *   - properties   (optional JSON Map of free-form metadata)
 *
 * ObservedProperty has no foreign keys of its own; Datastream (STA-005)
 * references it. `definition` is sized to accept long vocabulary URLs without
 * hitting the row-level limit.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('observed_properties', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->string('definition', 2048);
            $table->text('description');
            $table->jsonb('properties')->default('{}')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('observed_properties');
    }
};
