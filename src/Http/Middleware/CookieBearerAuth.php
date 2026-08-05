<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lifts an HttpOnly session cookie into the `Authorization: Bearer` header.
 *
 * Browser portals cannot read HttpOnly cookies from JavaScript, so they
 * cannot manually attach a Bearer token to `fetch()`. This middleware
 * bridges the gap: when the request arrives without an Authorization
 * header but carries the configured session cookie (default
 * `access_token`), we copy the cookie value into the Authorization
 * header before downstream auth middleware runs. The existing bearer-
 * token auth path then handles the request unchanged.
 *
 * Must be registered BEFORE the host-supplied auth guard middleware.
 */
final class CookieBearerAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->enabled()) {
            /** @var Response $response */
            $response = $next($request);

            return $response;
        }

        if (! $request->headers->has('Authorization')) {
            $cookieName = $this->cookieName();
            $value = $request->cookies->get($cookieName);

            if (is_string($value) && $value !== '') {
                $request->headers->set('Authorization', 'Bearer '.$value);
            }
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }

    private function enabled(): bool
    {
        return (bool) config('sensorthings.auth.cookie_bearer_enabled', true);
    }

    private function cookieName(): string
    {
        $name = config('sensorthings.auth.cookie_name', 'access_token');

        return is_string($name) && $name !== '' ? $name : 'access_token';
    }
}
