<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS handler for the STA route group.
 *
 * Enables browser clients (the portal) to call STA directly without an
 * intermediate ANT-trigger proxy. The middleware is conservative:
 *
 *  - Origins are an explicit allow-list from `sensorthings.cors.allowed_origins`
 *    (comma-separated env value). Empty list disables CORS entirely so the
 *    package keeps its server-to-server default.
 *  - When the requesting Origin is allowed, the response mirrors it back
 *    in `Access-Control-Allow-Origin` (browsers reject `*` together with
 *    credentials, per Fetch spec).
 *  - Wildcard `*` means "allow any origin". With `allow_credentials=false`
 *    we emit a literal `*`. With credentials enabled the Fetch spec forbids
 *    `*`, so we instead reflect the caller's Origin back verbatim (plus
 *    `Vary: Origin`) — that keeps "open to all" working for credentialed
 *    (cookie/bearer) requests, which a literal `*` would break.
 *  - Preflight (OPTIONS) requests are answered with a 204 here so they
 *    never reach downstream auth middleware.
 */
final class HandleCors
{
    private const string ALLOWED_METHODS = 'GET, POST, PATCH, PUT, DELETE, OPTIONS';

    private const string ALLOWED_HEADERS = 'Content-Type, Authorization, X-Requested-With, Accept';

    private const string EXPOSED_HEADERS = 'Location, ETag, Link';

    private const string MAX_AGE = '600';

    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');
        $allowedOrigin = $this->resolveAllowedOrigin($origin);

        if ($request->isMethod('OPTIONS')) {
            $response = new Response('', 204);
            $this->applyHeaders($response, $allowedOrigin);

            return $response;
        }

        /** @var Response $response */
        $response = $next($request);
        $this->applyHeaders($response, $allowedOrigin);

        return $response;
    }

    private function applyHeaders(Response $response, ?string $allowedOrigin): void
    {
        if ($allowedOrigin === null) {
            return;
        }

        $response->headers->set('Access-Control-Allow-Origin', $allowedOrigin);

        if ($allowedOrigin !== '*') {
            // Caches must vary by Origin when the value is reflected, otherwise
            // a response cached for one origin can leak to another.
            $response->headers->set('Vary', 'Origin');
        }

        if ($this->allowCredentials() && $allowedOrigin !== '*') {
            $response->headers->set('Access-Control-Allow-Credentials', 'true');
        }

        $response->headers->set('Access-Control-Allow-Methods', self::ALLOWED_METHODS);
        $response->headers->set('Access-Control-Allow-Headers', self::ALLOWED_HEADERS);
        $response->headers->set('Access-Control-Expose-Headers', self::EXPOSED_HEADERS);
        $response->headers->set('Access-Control-Max-Age', self::MAX_AGE);
    }

    private function resolveAllowedOrigin(?string $requestOrigin): ?string
    {
        $allowed = $this->allowedOrigins();

        if ($allowed === []) {
            return null;
        }

        $credentials = $this->allowCredentials();

        // Wildcard = allow any origin. Without credentials we can emit a
        // literal `*`; with credentials the Fetch spec forbids `*`, so we
        // reflect the caller's Origin back instead (credentialed requests
        // then succeed against any origin).
        if (in_array('*', $allowed, true)) {
            if (! $credentials) {
                return '*';
            }

            return ($requestOrigin !== null && $requestOrigin !== '') ? $requestOrigin : null;
        }

        if ($requestOrigin === null || $requestOrigin === '') {
            return null;
        }

        if (in_array($requestOrigin, $allowed, true)) {
            return $requestOrigin;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function allowedOrigins(): array
    {
        $raw = config('sensorthings.cors.allowed_origins', '');

        if (is_array($raw)) {
            $items = $raw;
        } elseif (is_string($raw)) {
            $items = explode(',', $raw);
        } else {
            return [];
        }

        $out = [];
        foreach ($items as $item) {
            if (! is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed !== '') {
                $out[] = $trimmed;
            }
        }

        return $out;
    }

    private function allowCredentials(): bool
    {
        return (bool) config('sensorthings.cors.allow_credentials', true);
    }
}
