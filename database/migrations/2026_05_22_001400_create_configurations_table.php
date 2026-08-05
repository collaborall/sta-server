<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RQ3 — `configurations` table per references/RQ3-SPEC.md §1.5.
 *
 * Holds the per-Thing configuration history. App-level rules:
 *   - At most one `status='active'` row per `thing_id`.
 *   - Templates (`status='template'`) carry `thing_id = NULL` and live as
 *     reusable defaults per DeviceModel.
 *
 * Both rules are enforced application-side; we deliberately do not encode
 * them as Postgres partial-unique indexes to keep template introduction
 * cheap. `schema_snapshot` is a point-in-time copy of `DeviceModel.config_schema`
 * to keep historical rows interpretable after the model evolves.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('configurations', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('thing_id')->nullable();
            $table->unsignedBigInteger('device_model_id');
            $table->string('status', 16);
            $table->timestampTz('valid_from')->useCurrent();
            $table->jsonb('payload')->default('{}');
            $table->jsonb('schema_snapshot')->default('{}');
            $table->timestampsTz();

            $table->foreign('thing_id')
                ->references('id')->on('things')
                ->cascadeOnDelete();
            $table->foreign('device_model_id')
                ->references('id')->on('device_models')
                ->restrictOnDelete();

            $table->index('thing_id', 'configurations_thing_id_index');
            $table->index('status', 'configurations_status_index');
            $table->index(['thing_id', 'status'], 'configurations_thing_status_index');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('configurations');
    }
};
