<?php

declare(strict_types=1);

namespace App\Modules\SensorThings\Policies;

use Laravel\Sanctum\Contracts\HasApiTokens;

/**
 * Maps users onto the package's abstract abilities: `sta.read`, `sta.write`
 * and (for DeviceSecret mutations) `secrets.write`.
 *
 * The bearer token is the access boundary: a caller may only perform an
 * action its token was granted the matching ability for. A token issued with
 * only `sta.read` cannot write, and a token without `secrets.write` cannot
 * mutate DeviceSecrets — so the read/write split issued at
 * `POST /v1.1/auth/tokens` is actually enforced.
 *
 * `tokenCan()` returns `false` for a user that is not authenticated by a
 * Sanctum token (e.g. session auth), which is the safe default for this
 * token-only host. Production deployments may instead map onto real
 * permission rows (see the vendored example under
 * docs/integration/ant-backend/.../SensorThingsAccessPolicy.php).
 */
final class SensorThingsAccessPolicy
{
    public function read(?object $user): bool
    {
        return $this->tokenCan($user, 'sta.read');
    }

    public function write(?object $user): bool
    {
        return $this->tokenCan($user, 'sta.write');
    }

    /**
     * DeviceSecret mutations require the dedicated `secrets.write` ability so
     * a general `sta.write` token cannot read or rotate device credentials.
     */
    public function secretsWrite(?object $user): bool
    {
        return $this->tokenCan($user, 'secrets.write');
    }

    /**
     * Resolve the token-ability check without assuming the user is a Sanctum
     * token holder. Any authenticated principal that does not carry a
     * Sanctum access token is denied — fail closed.
     */
    private function tokenCan(?object $user, string $ability): bool
    {
        if (! $user instanceof HasApiTokens) {
            return false;
        }

        return $user->tokenCan($ability);
    }
}
