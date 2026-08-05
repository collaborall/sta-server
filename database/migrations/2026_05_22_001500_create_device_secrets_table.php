<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * RQ3 — `device_secrets` table per references/RQ3-SPEC.md §1.6.
 *
 * Holds opaque, connector-encrypted material the server never decrypts.
 * `value_encrypted` is base64(libsodium crypto_box_seal(plaintext, connector_pubkey))
 * — the corresponding private key lives in the connector's environment and
 * is never available server-side (SPEC §1.6 / §3.1).
 *
 * `pubkey_fingerprint` (sha256-hex of the encrypting public key) is recorded
 * to give operators an audit trail for which connector key was used and to
 * make rotate-secret tasks idempotent.
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('device_secrets', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->unsignedBigInteger('thing_id');
            $table->string('name', 255);
            $table->string('type', 32);
            $table->text('value_encrypted');
            $table->string('pubkey_fingerprint', 64);
            $table->timestampsTz();

            $table->foreign('thing_id')
                ->references('id')->on('things')
                ->cascadeOnDelete();

            $table->unique(['thing_id', 'name'], 'device_secrets_thing_name_unique');
            $table->index('thing_id', 'device_secrets_thing_id_index');
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('device_secrets');
    }
};
