<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

/**
 * Package-local Sanctum token model bound to the `pgsql_sta` connection.
 *
 * Sanctum's shipped model defaults to the host application's default DB
 * connection — sta-server stores all of its state on the dedicated
 * `pgsql_sta` connection, so we subclass and rebind. Wired into Sanctum
 * via `Sanctum::usePersonalAccessTokenModel(self::class)` in
 * `SensorThingsServiceProvider::boot()`.
 *
 * @property int $id
 * @property string $tokenable_type
 * @property int $tokenable_id
 * @property string $name
 * @property string $token
 * @property array<int, string>|null $abilities
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class PersonalAccessToken extends SanctumPersonalAccessToken
{
    protected $connection = 'pgsql_sta';
}
