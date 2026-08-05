<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Middleware;

use Closure;
use Collaborall\TestbedSensordataServer\Support\AssertsExtensions;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs the Postgres extension assertion once on first inbound request.
 *
 * RULES.md R3.2 — `php artisan serve` and `sail up` must fail fast when
 * `timescaledb` or `postgis` are missing. We delay the check from boot() to
 * the first request because at boot time the framework's exception handler
 * is wired but provider boot exceptions short-circuit Testbench setup,
 * making the fail-fast path untestable. Running it as middleware lets the
 * existing StaExceptionRenderer translate MissingExtensionException into
 * the STA-503-EXT envelope and lets a feature test exercise the wiring.
 *
 * The check is cached after its first success so subsequent requests pay
 * a single boolean lookup.
 */
final class EnsureExtensionsAvailable
{
    private static bool $verified = false;

    public function __construct(
        private readonly Container $container,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! self::$verified) {
            // reason: resolve AssertsExtensions lazily so tests that swap in a
            // stub via $app->bind / $app->instance after middleware construction
            // (e.g. ExtensionGuardBootTest) see the current binding, not a
            // constructor-captured one. The static $verified flag still caches
            // the successful path so the guard runs at most once per process.
            $guard = $this->container->make(AssertsExtensions::class);
            $guard->assert();
            self::$verified = true;
        }

        /** @var Response $response */
        $response = $next($request);

        return $response;
    }

    /**
     * Reset the cached verification flag. Test-only — production code never
     * needs to recheck.
     */
    public static function reset(): void
    {
        self::$verified = false;
    }
}
