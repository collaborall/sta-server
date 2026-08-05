<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `things` table on the dedicated pgsql_sta connection.
 *
 * OGC 15-078r6 § 8.2.1 — Thing entity. Holds three OGC properties:
 *   - name        (required string)
 *   - description (optional string)
 *   - properties  (optional JSON map of free-form metadata)
 *
 * Foreign keys from Datastream and HistoricalLocation land in STA-003 / 004.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('things', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->jsonb('properties')->default('{}')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('things');
    }
};
