<?php

declare(strict_types=1);

namespace App\Modules\SensorThings\Http\Middleware;

use App\Modules\SensorThings\Exceptions\UnauthenticatedException;
use Closure;
use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Splits SensorThings routes into read and write paths and enforces a
 * different Gate ability for each. GET/HEAD/OPTIONS → sta.read,
 * POST/PATCH/PUT/DELETE → sta.write. DeviceSecret mutations require the
 * dedicated `secrets.write` ability instead of the general `sta.write` so a
 * portal/connector token cannot rotate device credentials without being
 * granted that scope explicitly. The /v1.1/health endpoint bypasses both
 * gates so a portal can probe before any STA access has been granted
 * (ADR-0019).
 *
 * Reads are public when `sensorthings.public_reads` is true (the demo
 * default: the Sensor Portal and other viewers read without a token).
 * Everything else needs a valid Sanctum bearer token: 401 without one, 403
 * when the token lacks the ability.
 *
 * The middleware resolves the Sanctum guard itself instead of relying on an
 * `auth:sanctum` entry before it in the route group: that entry would reject
 * every anonymous request, including the public reads.
 */
final class StaGate
{
    private const array BYPASS_ROUTES = [
        'sensorthings.health',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $routeName = $request->route()?->getName();
        if (is_string($routeName) && in_array($routeName, self::BYPASS_ROUTES, true)) {
            return $this->pass($request, $next);
        }

        if ($request->isMethodSafe() && (bool) config('sensorthings.public_reads', false)) {
            return $this->pass($request, $next);
        }

        $abilities = (array) config('sensorthings.gates', [
            'read' => 'sta.read',
            'write' => 'sta.write',
            'secrets_write' => 'secrets.write',
        ]);

        $ability = $this->abilityFor($request, $routeName, $abilities);

        $user = Auth::guard('sanctum')->user();
        if ($user === null) {
            throw UnauthenticatedException::forGate($ability);
        }

        // Make the token's user the request user, so controllers see the same
        // principal the gate checked.
        Auth::setUser($user);

        if (Gate::forUser($user)->denies($ability)) {
            throw ForbiddenException::forGate($ability);
        }

        return $this->pass($request, $next);
    }

    /**
     * @param array<string, mixed> $abilities
     */
    private function abilityFor(Request $request, ?string $routeName, array $abilities): string
    {
        if ($request->isMethodSafe()) {
            return (string) ($abilities['read'] ?? 'sta.read');
        }

        // DeviceSecret writes are scoped to `secrets.write`. Route names are
        // `sensorthings.DeviceSecrets.*` (created by the staResource macro).
        if (is_string($routeName) && str_contains($routeName, '.DeviceSecrets.')) {
            return (string) ($abilities['secrets_write'] ?? 'secrets.write');
        }

        return (string) ($abilities['write'] ?? 'sta.write');
    }

    private function pass(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
