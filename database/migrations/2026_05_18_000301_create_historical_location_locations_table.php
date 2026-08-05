<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `historical_location_locations` many-to-many pivot on pgsql_sta.
 *
 * OGC 15-078r6 § 8.2.3 — a HistoricalLocation captures the set of Locations
 * associated with a Thing at the moment of mutation. A Thing can be tied to
 * multiple Locations across encodingTypes (see ADR-0008 / STA-003), so the
 * snapshot is a many-to-many between HistoricalLocation and Location.
 *
 * Composite primary key (historical_location_id, location_id) prevents
 * duplicate snapshot rows. ON DELETE CASCADE on both FKs keeps the pivot
 * consistent when either parent is removed — matching the cascade policy
 * locked for `thing_locations` in STA-003.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('historical_location_locations', function (Blueprint $table): void {
            $table->unsignedBigInteger('historical_location_id');
            $table->unsignedBigInteger('location_id');

            $table->primary(['historical_location_id', 'location_id']);

            $table->foreign('historical_location_id')
                ->references('id')->on('historical_locations')
                ->cascadeOnDelete();

            $table->foreign('location_id')
                ->references('id')->on('locations')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('historical_location_locations');
    }
};
