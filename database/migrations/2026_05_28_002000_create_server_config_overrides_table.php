<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `server_config_overrides` table on the dedicated pgsql_sta
 * connection.
 *
 * Backs the runtime-editable subset of `GET|POST /v1.1/config`
 * (docs/management-api-spec.md §9).
 * The file config in `config/sensorthings.php` is env-backed and therefore
 * read-only at runtime; this table is the persistence layer that lets the
 * management portal change pagination / odata / bulk / conformance knobs
 * without a deploy or a server restart. The ServerConfigService loads the
 * rows here over the file defaults on every read.
 *
 * Schema choices:
 *   - A flat key/value store keyed on a dotted config path (e.g.
 *     `pagination.max_top`, `conformance.schedule`). One row per overridden
 *     leaf keeps the writer additive — a sparse PATCH only upserts the leaves
 *     it touches and never has to read-modify-write a whole JSON blob, so two
 *     concurrent single-leaf writes do not clobber each other.
 *   - JSONB `value` so the column holds the original scalar type (int, string,
 *     null, list) verbatim. The service casts back to the documented shape on
 *     read; clamping happens before the row is written.
 *   - TEXT PK on `key` — opaque dotted path, naturally unique, upsert target.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('server_config_overrides', function (Blueprint $table): void {
            $table->text('key')->primary();
            $table->jsonb('value')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('server_config_overrides');
    }
};
