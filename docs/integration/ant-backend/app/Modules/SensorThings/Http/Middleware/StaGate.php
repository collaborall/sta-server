<?php

declare(strict_types=1);

namespace App\Modules\SensorThings\Http\Middleware;

use Closure;
use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Contracts\HasAbilities;
use Symfony\Component\HttpFoundation\Response;

/**
 * Splits SensorThings routes into read and write paths and enforces a
 * different Gate ability for each (RULES.md R6.1).
 *
 * GET, HEAD, OPTIONS → sta.read
 * POST, PATCH, PUT, DELETE → sta.write
 *
 * The management `/v1.1/health` endpoint is exempt from both gates so a
 * portal can probe the server before any STA access has been granted
 * (see docs/management-api-spec.md §1.1 and ADR-0019). The exemption
 * keys off the route name `sensorthings.health` so any future
 * management routes can opt in by adding their name to BYPASS_ROUTES
 * without changing this method.
 *
 * Denials throw ForbiddenException so the package's StaExceptionRenderer
 * emits the OGC error envelope (RULES.md R4.4). Using abort(403) here would
 * surface Laravel's default {message, errors} body and bypass the renderer.
 */
final class StaGate
{
    /**
     * @var list<string> Route names that bypass both sta.read and sta.write.
     */
    private const array BYPASS_ROUTES = [
        'sensorthings.health',
        // Auth endpoints must reach the controller without holding sta.read/
        // sta.write — login bootstraps the token; logout/me/tokens.* are
        // gated by `auth:sanctum` instead of this gate.
        'sensorthings.auth.login',
        'sensorthings.auth.logout',
        'sensorthings.auth.me',
        'sensorthings.auth.tokens.index',
        'sensorthings.auth.tokens.store',
        'sensorthings.auth.tokens.destroy',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $routeName = $request->route()?->getName();
        if (is_string($routeName) && in_array($routeName, self::BYPASS_ROUTES, true)) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        $abilities = (array) config('sensorthings.gates', [
            'read' => 'sta.read',
            'write' => 'sta.write',
            'secrets_write' => 'secrets.write',
        ]);

        // DeviceSecret mutations require the dedicated `secrets.write` ability
        // so a general `sta.write` token cannot rotate device credentials.
        if ($request->isMethodSafe()) {
            $ability = (string) ($abilities['read'] ?? 'sta.read');
        } elseif (is_string($routeName) && str_contains($routeName, '.DeviceSecrets.')) {
            $ability = (string) ($abilities['secrets_write'] ?? 'secrets.write');
        } else {
            $ability = (string) ($abilities['write'] ?? 'sta.write');
        }

        // reason: when the request was authenticated via a Sanctum token,
        // the token's `abilities` are the source of truth. Fall back to
        // the host's Gate registration only when no Sanctum token is
        // attached — that path covers session-based callers (e.g. the
        // ant-backend's own admin UI) where Gate definitions still apply.
        $user = $request->user();
        $token = ($user !== null && method_exists($user, 'currentAccessToken'))
            ? $user->currentAccessToken()
            : null;

        $allowed = false;
        if ($token instanceof HasAbilities) {
            $allowed = $token->can('*') || $token->can($ability);
        } else {
            $allowed = ! Gate::denies($ability);
        }

        if (! $allowed) {
            throw ForbiddenException::forGate($ability);
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }
}
