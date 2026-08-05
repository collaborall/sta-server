<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `locations` table on the dedicated pgsql_sta connection.
 *
 * OGC 15-078r6 § 8.2.2 — Location entity. Holds the four OGC properties:
 *   - name          (required string)
 *   - description   (optional string)
 *   - encodingType  (required MIME — for v1 only `application/geo+json`)
 *   - location      (required geometry, GeoJSON-encoded in transit)
 *   - properties    (optional JSON Map of free-form metadata)
 *
 * The geometry column is PostGIS `geometry(Geometry, 4326)` per RULES.md R3.4;
 * SRID 4326 (WGS 84) is hardcoded so reads from the OGC CTS can rely on a
 * stable spatial reference. A GIST index on `location` is created so the
 * spatial $filter operators that land in STA-010 hit the index path.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        // reason: Schema::create's Blueprint has no native PostGIS column type,
        // so the geometry column is added with a raw DDL statement after the
        // table exists. Using DB::statement() during migrate is permitted —
        // RULES.md R3.6 forbids runtime DDL, not migration-time DDL.
        Schema::connection($this->connection)->create('locations', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->string('encoding_type', 255);
            $table->jsonb('properties')->default('{}')->nullable();
            $table->timestampsTz();
        });

        DB::connection($this->connection)->statement(
            'ALTER TABLE locations ADD COLUMN location geometry(Geometry, 4326) NOT NULL',
        );

        DB::connection($this->connection)->statement(
            'CREATE INDEX locations_location_gix ON locations USING GIST (location)',
        );
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('locations');
    }
};
