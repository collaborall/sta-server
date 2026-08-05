<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RQ3 — `device_model_connector_compat` self-join pivot per
 * references/RQ3-SPEC.md §1.4. Tracks which connector DeviceModels can host
 * which device DeviceModels — drives the compatibility filter in the
 * onboarding wizard.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('device_model_connector_compat', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('device_model_id');
            $table->unsignedBigInteger('connector_device_model_id');
            $table->timestampsTz();

            $table->foreign('device_model_id')
                ->references('id')->on('device_models')
                ->cascadeOnDelete();
            $table->foreign('connector_device_model_id')
                ->references('id')->on('device_models')
                ->cascadeOnDelete();

            $table->unique(
                ['device_model_id', 'connector_device_model_id'],
                'device_model_connector_compat_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('device_model_connector_compat');
    }
};
