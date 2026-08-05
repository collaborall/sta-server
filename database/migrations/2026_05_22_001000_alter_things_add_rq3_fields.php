<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RQ3 — extend the `things` table with the two columns required to express
 * the device/connector taxonomy from references/RQ3-SPEC.md §1.1.
 *
 *   - `type`                       — application-side enum (`device`,
 *                                    `connector`, `other`). Default `device`
 *                                    so existing rows stay valid. No DB-side
 *                                    CHECK constraint: keep the taxonomy
 *                                    extensible without a migration.
 *   - `controlling_connector_id`   — nullable self-FK pointing at the
 *                                    connector Thing that owns the device.
 *                                    Only meaningful for `type='device'`.
 *                                    `ON DELETE RESTRICT` so a connector
 *                                    can never be removed while it still
 *                                    controls devices.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->table('things', function (Blueprint $table): void {
            $table->string('type', 32)->default('device')->after('properties');
            $table->unsignedBigInteger('controlling_connector_id')->nullable()->after('type');

            $table->index('type', 'things_type_index');
            $table->index('controlling_connector_id', 'things_controlling_connector_id_index');

            $table->foreign('controlling_connector_id')
                ->references('id')->on('things')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->table('things', function (Blueprint $table): void {
            $table->dropForeign(['controlling_connector_id']);
            $table->dropIndex('things_controlling_connector_id_index');
            $table->dropIndex('things_type_index');
            $table->dropColumn(['controlling_connector_id', 'type']);
        });
    }
};
