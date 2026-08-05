<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\MissingExtensionException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Placeholder migration that verifies the pgsql_sta connection is reachable
 * and the required Postgres extensions are installed.
 *
 * STA-011 will land the real schema (observations hypertable, geometry
 * columns, foreign keys). This migration exists only so that `artisan
 * migrate --connection=pgsql_sta` exercises the connection and surfaces a
 * clear error if timescaledb or postgis are absent (RULES.md R3.2).
 */
return new class extends Migration
{
    protected $connection = 'pgsql_sta';

    public function up(): void
    {
        $connectionName = (string) config('sensorthings.connection', 'pgsql_sta');
        /** @var array<int, string> $required */
        $required = (array) config('sensorthings.extensions_required', ['timescaledb', 'postgis']);

        /** @var array<int, object{extname: string}> $rows */
        $rows = DB::connection($connectionName)->select(
            'SELECT extname FROM pg_extension WHERE extname = ANY (?::text[])',
            ['{'.implode(',', $required).'}'],
        );

        $present = array_map(static fn (object $row): string => (string) $row->extname, $rows);
        $missing = array_values(array_diff($required, $present));

        if ($missing !== []) {
            throw MissingExtensionException::forConnection($connectionName, $missing);
        }
    }

    public function down(): void
    {
        // Nothing to revert — this migration is a runtime assertion.
    }
};
