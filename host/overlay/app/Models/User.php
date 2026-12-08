<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\Contracts\HasApiTokens as HasApiTokensContract;
use Laravel\Sanctum\HasApiTokens;

/**
 * Demo User model. We never expose registration or session-cookie auth — the
 * only thing this model carries are Sanctum personal access tokens issued by
 * `DemoStaServerSeeder` for connectors and the portal.
 *
 * Implements the Sanctum contract so SensorThingsAccessPolicy (which checks
 * `instanceof HasApiTokens` and fails closed otherwise) can see the token
 * abilities. Without it every token was denied once the gate was active.
 */
class User extends Authenticatable implements HasApiTokensContract
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens;

    use HasFactory;
    use Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
