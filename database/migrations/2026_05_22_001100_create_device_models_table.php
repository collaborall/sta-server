<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RQ3 — `device_models` table per references/RQ3-SPEC.md §1.2.
 *
 * Catalogue of device templates. Each row owns:
 *   - `config_schema`   — JSON-schema that future Configuration.payload rows
 *                         must conform to (validated application-side; no DB
 *                         constraint, the schema is itself JSON).
 *   - `decoder_ref`     — opaque external reference (URI / name) to a future
 *                         decoder entity. The Decoder entity is explicitly
 *                         out of scope this round (SPEC §6) — `decoder_ref`
 *                         is therefore a free string.
 *   - `properties`      — free-form metadata Map (manufacturer, model
 *                         number, firmware, …).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('device_models', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->jsonb('config_schema')->default('{}');
            $table->string('decoder_ref', 255)->nullable();
            $table->jsonb('properties')->default('{}');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('device_models');
    }
};
