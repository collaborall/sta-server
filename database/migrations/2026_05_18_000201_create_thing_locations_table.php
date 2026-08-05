<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `thing_locations` many-to-many pivot on pgsql_sta.
 *
 * OGC 15-078r6 § 8.2.1.1 and § 8.2.2 — a Thing has 0..* Locations and a
 * Location has 0..* Things. A pivot is required because the spec allows a
 * Thing to carry multiple Locations across different `encodingType`s (e.g.
 * a GeoJSON pad plus a future textual encoding) and a single Location can be
 * shared by multiple Things.
 *
 * Composite primary key (thing_id, location_id) prevents duplicate
 * associations. ON DELETE CASCADE on both FKs keeps the join table consistent
 * when either side is removed; the OGC spec does not mandate cascading but it
 * matches the reference server and avoids dangling pivot rows.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('thing_locations', function (Blueprint $table): void {
            $table->unsignedBigInteger('thing_id');
            $table->unsignedBigInteger('location_id');

            $table->primary(['thing_id', 'location_id']);

            $table->foreign('thing_id')
                ->references('id')->on('things')
                ->cascadeOnDelete();

            $table->foreign('location_id')
                ->references('id')->on('locations')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('thing_locations');
    }
};
