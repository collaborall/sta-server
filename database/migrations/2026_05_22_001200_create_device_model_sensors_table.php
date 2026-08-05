<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RQ3 — `device_model_sensors` pivot per references/RQ3-SPEC.md §1.3.
 *
 * Resolves the M:N relationship between DeviceModel and Sensor, but carries
 * extra columns (observed_property, UoM, name_template) used during device
 * onboarding to materialise Datastream rows. A plain belongsToMany pivot
 * is therefore not sufficient — it gets its own table and a dedicated
 * Eloquent pivot model.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('device_model_sensors', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('device_model_id');
            $table->unsignedBigInteger('sensor_id');
            $table->unsignedBigInteger('observed_property_id');
            $table->jsonb('unit_of_measurement');
            $table->string('name_template', 255)->nullable();
            $table->timestampsTz();

            $table->foreign('device_model_id')
                ->references('id')->on('device_models')
                ->cascadeOnDelete();
            $table->foreign('sensor_id')
                ->references('id')->on('sensors')
                ->restrictOnDelete();
            $table->foreign('observed_property_id')
                ->references('id')->on('observed_properties')
                ->restrictOnDelete();

            $table->unique(
                ['device_model_id', 'sensor_id', 'observed_property_id'],
                'device_model_sensors_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('device_model_sensors');
    }
};
