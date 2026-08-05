<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `features_of_interest` table on the dedicated pgsql_sta
 * connection.
 *
 * OGC 15-078r6 § 8.2.8 — FeatureOfInterest entity. Holds the four OGC
 * properties:
 *   - name          (required string)
 *   - description   (required string — OGC § 8.2.8 marks Mandatory)
 *   - encodingType  (required MIME — for v1 only `application/geo+json`)
 *   - feature       (required geometry, GeoJSON-encoded in transit)
 *   - properties    (optional JSON Map of free-form metadata)
 *
 * Second adopter of the PostGIS `geometry(Geometry, 4326)` column pattern
 * locked by STA-003 (Location); RULES.md R3.4 and docs/adr/0007 govern the
 * column shape. A GIST index on `feature` matches the policy locked for
 * `locations.location` so spatial `$filter` operators (STA-010) hit the
 * index path uniformly across both geometry-bearing entities.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        // reason: Schema::create's Blueprint has no native PostGIS column type,
        // so the geometry column is added with a raw DDL statement after the
        // table exists. RULES.md R3.6 forbids runtime DDL — DDL at migration
        // time is the sanctioned path. Same pattern as `locations.location`.
        Schema::connection($this->connection)->create('features_of_interest', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->text('description');
            $table->string('encoding_type', 255);
            $table->jsonb('properties')->default('{}');
            $table->timestampsTz();
        });

        DB::connection($this->connection)->statement(
            'ALTER TABLE features_of_interest ADD COLUMN feature geometry(Geometry, 4326) NOT NULL',
        );

        DB::connection($this->connection)->statement(
            'CREATE INDEX features_of_interest_feature_gix ON features_of_interest USING GIST (feature)',
        );
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('features_of_interest');
    }
};
