<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Override;

/**
 * One overridden leaf of the runtime-editable server configuration.
 *
 * Backs `GET|POST /v1.1/config` (docs/management-api-spec.md §9). Each row
 * holds one dotted config path (`pagination.max_top`, `conformance.schedule`,
 * …) and its JSON-encoded value. The {@see ServerConfigService}
 * loads every row over the `config/sensorthings.php` defaults on read, so a
 * value persisted here is reflected by the next `GET /v1.1/config` without a
 * server restart.
 *
 * The model lives on `pgsql_sta` alongside the OGC entity tables and the
 * `conformance_runs` audit table. `key` is the TEXT primary key; the service
 * upserts on it so a sparse PATCH touches only the leaves it changes.
 *
 * @property string $key
 * @property mixed $value
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class ServerConfigOverride extends Model
{
    protected $table = 'server_config_overrides';

    protected $connection = 'pgsql_sta';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'key',
        'value',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            // reason: 'json' (not 'array') so a scalar leaf — int, string,
            // null — round-trips as its original PHP type rather than being
            // coerced into an array. The service relies on the exact scalar
            // type when it rebuilds the snake_case snapshot.
            'value' => 'json',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
