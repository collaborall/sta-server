<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RQ3 — `tasks` table per references/RQ3-SPEC.md §1.7.
 *
 * OGC Tasking-Extension `Task` entity (subset). `status` is the enum
 * `{created, pending, running, completed, failed}` and is the field on which
 * the MQTT publisher fires (SPEC §2): every transition into `pending` emits
 * one retained=false QoS-1 message on `v1.1/Tasks/{taskingCapabilityId}`.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('tasks', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('tasking_capability_id');
            $table->timestampTz('creation_time')->useCurrent();
            $table->jsonb('tasking_parameters');
            $table->string('status', 16)->default('created');
            $table->jsonb('result')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->foreign('tasking_capability_id')
                ->references('id')->on('tasking_capabilities')
                ->cascadeOnDelete();

            $table->index('tasking_capability_id', 'tasks_tasking_capability_id_index');
            $table->index('status', 'tasks_status_index');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('tasks');
    }
};
