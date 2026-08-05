<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RQ3 — `tasking_capabilities` table per references/RQ3-SPEC.md §1.7.
 *
 * Minimal subset of OGC Tasking-Extension (17-079r1). The `thing_id` must
 * point at a Thing with `type='connector'` — enforced application-side
 * (no DB CHECK because the rule reaches across rows of the same table).
 *
 * `tasking_parameters` is a free-form JSON schema (SWE-DataRecord-shaped)
 * describing the structure of `Task.taskingParameters`.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('tasking_capabilities', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('thing_id');
            $table->jsonb('tasking_parameters')->default('{}');
            $table->jsonb('properties')->default('{}');
            $table->timestampsTz();

            $table->foreign('thing_id')
                ->references('id')->on('things')
                ->cascadeOnDelete();

            $table->index('thing_id', 'tasking_capabilities_thing_id_index');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('tasking_capabilities');
    }
};
