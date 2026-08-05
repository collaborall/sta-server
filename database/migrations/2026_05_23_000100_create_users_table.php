<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the `users` table on the dedicated pgsql_sta connection.
 *
 * Each sta-server instance owns its own single-tenant user pool. The portal
 * (ANT side) stores a bearer token per server in its own `servers` table and
 * authenticates against this user pool to mint additional scoped tokens.
 *
 * Bootstrapped by the `sta:install` artisan command (see InstallCommand).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        Schema::connection($this->connection)->create('users', function (Blueprint $table): void {
            $table->bigIncrements('id');
            $table->string('name', 255);
            $table->string('email', 255)->unique();
            $table->timestampTz('email_verified_at')->nullable();
            $table->string('password', 255);
            $table->rememberToken();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('users');
    }
};
