<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use DateTimeInterface;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Laravel\Sanctum\PersonalAccessToken;
use Override;

/**
 * Single-tenant operator account for an sta-server instance.
 *
 * Each sta-server installation owns its own user pool — there is no
 * multi-tenant scaffolding. The portal (ANT side) authenticates against
 * `POST /v1.1/auth/login` using one of these accounts, then issues
 * scoped Sanctum tokens via `POST /v1.1/auth/tokens` and stores them
 * in the portal's server-registry table.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property DateTimeInterface|null $email_verified_at
 * @property string|null $remember_token
 */
final class User extends Authenticatable
{
    /** @use HasApiTokens<PersonalAccessToken> */
    use HasApiTokens;

    protected $connection = 'pgsql_sta';

    protected $table = 'users';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /** @var list<string> */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
