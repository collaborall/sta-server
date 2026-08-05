<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer;

use Closure;
use Collaborall\TestbedSensordataServer\Console\Commands\ConformanceCommand;
use Collaborall\TestbedSensordataServer\Console\Commands\ConformancePruneCommand;
use Collaborall\TestbedSensordataServer\Console\Commands\InstallCommand;
use Collaborall\TestbedSensordataServer\Console\Commands\OpenApiGenerateCommand;
use Collaborall\TestbedSensordataServer\Console\Commands\OpenApiVerifyCommand;
use Collaborall\TestbedSensordataServer\Entities\Observers\ThingLocationPivotObserver;
use Collaborall\TestbedSensordataServer\Entities\PersonalAccessToken;
use Collaborall\TestbedSensordataServer\Entities\ThingLocationPivot;
use Collaborall\TestbedSensordataServer\Exceptions\StaException;
use Collaborall\TestbedSensordataServer\Exceptions\StaExceptionRenderer;
use Collaborall\TestbedSensordataServer\Exceptions\UnexpectedException;
use Collaborall\TestbedSensordataServer\Http\Middleware\CookieBearerAuth;
use Collaborall\TestbedSensordataServer\Http\Middleware\EnsureExtensionsAvailable;
use Collaborall\TestbedSensordataServer\Http\Middleware\HandleCors;
use Collaborall\TestbedSensordataServer\Services\EloquentServerConfigOverrideStore;
use Collaborall\TestbedSensordataServer\Services\HistoricalLocationRecorder;
use Collaborall\TestbedSensordataServer\Services\ServerConfigOverrideStore;
use Collaborall\TestbedSensordataServer\Services\Tasking\TaskMqttPublisher;
use Collaborall\TestbedSensordataServer\Support\AssertsExtensions;
use Collaborall\TestbedSensordataServer\Support\ExtensionGuard;
use Collaborall\TestbedSensordataServer\Support\RouteMacros;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Routing\RouteUrlGenerator;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Override;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Boots the OGC SensorThings API v1.1 package into a Laravel 12 host.
 *
 * Implements OGC 15-078r6 § 9 (Resource path & request encoding) wiring only.
 * Entity-specific behaviour is registered by the controllers as they are
 * introduced in subsequent tickets (STA-002+).
 */
final class SensorThingsServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sensorthings.php', 'sensorthings');

        $this->app->singleton(ExtensionGuard::class);

        // reason: bind() rather than singleton() so test suites that swap in
        // a stub via `$app->bind(AssertsExtensions::class, ...)` or
        // `$app->instance(...)` are honoured. Singleton binding caches the
        // first-resolved instance, which would shadow later overrides and
        // make the boot-fail-fast tests flaky under random test ordering.
        if (! $this->app->bound(AssertsExtensions::class)) {
            $this->app->bind(AssertsExtensions::class, ExtensionGuard::class);
        }

        // reason: HistoricalLocationRecorder always writes to pgsql_sta; the
        // recorder constructor takes the connection by interface so it can
        // be swapped in tests. Binding here lets the controller and the
        // pivot observer share one instance.
        $this->app->singleton(HistoricalLocationRecorder::class, function (Application $app): HistoricalLocationRecorder {
            /** @var ConnectionResolverInterface $resolver */
            $resolver = $app->make('db');
            /** @var ConnectionInterface $connection */
            $connection = $resolver->connection('pgsql_sta');

            return new HistoricalLocationRecorder($connection);
        });

        // RQ3 §2 — TaskMqttPublisher is resolved by TaskController. Singleton
        // so the underlying broker connection settings are read once per
        // request lifecycle (the client itself is created per-publish).
        $this->app->singleton(TaskMqttPublisher::class);

        // Management API §9 — the server-config endpoint reads file defaults
        // overlaid with persisted runtime overrides. The store is bound behind
        // an interface so test suites can swap an in-memory double for the
        // Eloquent-backed `server_config_overrides` table on pgsql_sta.
        $this->app->bind(ServerConfigOverrideStore::class, EloquentServerConfigOverrideStore::class);

        $this->commands([
            InstallCommand::class,
            ConformanceCommand::class,
            ConformancePruneCommand::class,
            OpenApiGenerateCommand::class,
            OpenApiVerifyCommand::class,
        ]);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/sensorthings.php' => $this->configPath('sensorthings.php'),
        ], 'sensorthings-config');

        $this->publishes([
            __DIR__.'/../database/migrations' => $this->databasePath('migrations'),
        ], 'sensorthings-migrations');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        /** @var Router $router */
        $router = $this->app->make('router');
        RouteMacros::register($router);

        $this->allowParensInGeneratedUrls();

        $this->registerExceptionRenderer();
        $this->registerSanctum();
        $this->registerRoutes();
        $this->registerHistoricalLocationTrigger();
        $this->registerScheduledTasks();
    }

    /**
     * Bind Sanctum to the package-local PersonalAccessToken model (which is
     * pinned to the `pgsql_sta` connection) so issued tokens land on the
     * dedicated database alongside the users that own them. Gated by
     * `sensorthings.auth.sanctum_enabled` so a host that ships its own
     * auth stack can opt out without having to remove Sanctum from
     * composer.json.
     */
    private function registerSanctum(): void
    {
        if (! (bool) config('sensorthings.auth.sanctum_enabled', true)) {
            return;
        }
        if (! class_exists(Sanctum::class)) {
            return;
        }

        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
    }

    /**
     * Register the daily `sta:conformance:prune` sweep on the host's
     * scheduler. The host must run `php artisan schedule:work` (or a
     * cron entry running `schedule:run`) for the sweep to fire — the
     * package only declares the intent.
     *
     * STA-043 — see docs/adr/0018-conformance-http-layer.md retention
     * section.
     */
    private function registerScheduledTasks(): void
    {
        // reason: the scheduler binding only exists when the host
        // application's console kernel has booted. Resolving it inside
        // an afterResolving callback defers registration until the
        // bind happens, which keeps `php artisan package:discover`
        // and HTTP-only boot paths from triggering a Scheduler not-
        // bound failure.
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->command(ConformancePruneCommand::class)
                ->daily()
                ->name('sta:conformance:prune')
                ->withoutOverlapping();
        });
    }

    /**
     * Attach the `ThingLocationPivotObserver` so any insert / delete on the
     * `thing_locations` pivot creates a HistoricalLocation snapshot for the
     * affected Thing.
     *
     * Implements OGC 15-078r6 § 8.2.3 mutation trigger (ADR-0009). The
     * observer needs the `HistoricalLocationRecorder` singleton bound in
     * `register()` above.
     */
    private function registerHistoricalLocationTrigger(): void
    {
        ThingLocationPivot::observe(ThingLocationPivotObserver::class);
    }

    /**
     * OGC 15-078r6 § 9.2.3 mandates literal parentheses in the URL path
     * (`Things(1)`). Laravel's default URL generator percent-encodes `(`
     * and `)` as `%28` / `%29`, which breaks `route()` output for STA
     * routes. The RouteUrlGenerator's `dontEncode` table is a public
     * property — we lazily reach into it the first time a route is built
     * and append the parens entries. The host UrlGenerator is the same
     * binding the Laravel framework uses, so this affects every STA route
     * and nothing else (existing entries are untouched). See ADR-0008.
     */
    private function allowParensInGeneratedUrls(): void
    {
        // reason: `routeUrl()` is protected on \Illuminate\Routing\UrlGenerator.
        // We bind a closure to UrlGenerator's scope to reach the singleton
        // `routeGenerator` once it's been lazily instantiated; if it has not
        // been built yet we trigger it via the public `route()` helper on a
        // sentinel route name. The closure is invoked at boot, so by the time
        // the framework dispatches the first request the dontEncode table is
        // already mutated. Mutating a public property avoids reflection and
        // keeps PHPStan happy at level max.
        $url = $this->app->make('url');

        Closure::bind(function (): void {
            /** @var UrlGenerator $this */
            if ($this->routeGenerator === null) {
                $this->routeGenerator = new RouteUrlGenerator($this, $this->request);
            }
            $this->routeGenerator->dontEncode['%28'] = '(';
            $this->routeGenerator->dontEncode['%29'] = ')';
        }, $url, UrlGenerator::class)();
    }

    private function registerRoutes(): void
    {
        $prefixValue = config('sensorthings.route_prefix', 'v1.1');
        $prefix = is_string($prefixValue) ? $prefixValue : 'v1.1';

        // reason: CORS handler runs first so OPTIONS preflight short-circuits
        // before any auth or extension checks. CookieBearerAuth runs second so
        // the Authorization header is materialised from the session cookie
        // before the host's bearer-token guard inspects it.
        $middleware = [
            HandleCors::class,
            CookieBearerAuth::class,
        ];

        if (! $this->shouldSkipExtensionCheck()) {
            $middleware[] = EnsureExtensionsAvailable::class;
        }

        // reason: the host application contributes its auth guard and gate
        // middleware through `sensorthings.middleware` (a string[] of FQCNs
        // or middleware aliases). Merging them into the package's own group
        // here is what keeps the package routes evaluated exactly once — a
        // second `Route::group(...)` on the host wrapping the package route
        // file would re-evaluate every route and leak duplicates at the host
        // application root.
        $hostMiddleware = config('sensorthings.middleware', []);
        if (is_array($hostMiddleware)) {
            foreach ($hostMiddleware as $entry) {
                if (is_string($entry) && $entry !== '' && ! in_array($entry, $middleware, true)) {
                    $middleware[] = $entry;
                }
            }
        }

        Route::group([
            'prefix' => $prefix,
            'as' => 'sensorthings.',
            'middleware' => $middleware,
        ], function (): void {
            $this->loadRoutesFrom(__DIR__.'/../routes/sta.php');
        });
    }

    /**
     * Render package exceptions through the OGC error envelope rather than
     * Laravel's default {message,errors} shape (RULES.md R4.4).
     *
     * Two callbacks are registered: the first handles every package-typed
     * StaException; the second wraps any other Throwable into an
     * UnexpectedException so the same OGC envelope is emitted on the
     * generic 500 path (STA-025). The second callback explicitly skips
     * StaException instances so dispatch order between the two callbacks
     * does not matter to correctness.
     */
    private function registerExceptionRenderer(): void
    {
        $renderer = new StaExceptionRenderer;

        $handler = $this->app->make(ExceptionHandler::class);

        if (! method_exists($handler, 'renderable')) {
            return;
        }

        $handler->renderable(static fn (StaException $e, Request $request): mixed => $renderer->render($e));

        /** @var ConfigRepository $config */
        $config = $this->app->make(ConfigRepository::class);

        $prefixValue = $config->get('sensorthings.route_prefix', 'v1.1');
        $prefix = is_string($prefixValue) && $prefixValue !== '' ? trim($prefixValue, '/') : 'v1.1';

        // Framework HTTP exceptions (404 route miss, 405 wrong verb, 401
        // unauthenticated, …) never reach a package StaException, so without
        // this callback a `/v1.1` client would see Laravel's default
        // `{"message": ...}` body instead of the OGC envelope. Only requests
        // whose path falls under the STA prefix are converted — the host's
        // own routes keep the framework's default rendering.
        $handler->renderable(static function (HttpExceptionInterface $e, Request $request) use ($renderer, $prefix): mixed {
            if (! self::requestIsUnderStaPrefix($request, $prefix)) {
                return null;
            }

            return $renderer->renderHttpException($e);
        });

        $handler->renderable(static function (Throwable $e, Request $request) use ($renderer, $config): mixed {
            // StaException + HttpExceptionInterface are handled by the
            // dedicated callbacks above. This callback only converts the
            // otherwise-500 path into the OGC envelope.
            if ($e instanceof StaException || $e instanceof HttpExceptionInterface) {
                return null;
            }

            $debug = (bool) $config->get('app.debug', false);

            return $renderer->render(UnexpectedException::fromThrowable($e, $debug));
        });
    }

    /**
     * True when the request path falls under the configured STA route prefix
     * (e.g. `/v1.1/...`). Used to scope framework-exception envelope
     * conversion to the package's own routes.
     */
    private static function requestIsUnderStaPrefix(Request $request, string $prefix): bool
    {
        $path = trim($request->path(), '/');

        return $path === $prefix || str_starts_with($path, $prefix.'/');
    }

    /**
     * Decide whether the EnsureExtensionsAvailable middleware should be
     * attached to the STA route group.
     *
     * reason: RULES.md R3.2 mandates fail-fast on missing timescaledb /
     * postgis. We run the check via middleware on the first inbound HTTP
     * request rather than during provider boot — the middleware lets the
     * registered StaException renderer translate MissingExtensionException
     * into the STA-503-EXT envelope, gives the operator an actionable
     * message on the first hit against `php artisan serve` / `sail up`,
     * and keeps the failure path observable in feature tests. A short
     * skip-list excludes benign artisan commands (package:discover during
     * composer install, key:generate, config:cache, etc.) so they remain
     * usable when the database is unreachable.
     */
    private function shouldSkipExtensionCheck(): bool
    {
        if (! $this->app->runningInConsole()) {
            return false;
        }

        /** @var list<string> $argv */
        $argv = is_array($_SERVER['argv'] ?? null)
            ? array_values(array_filter($_SERVER['argv'], is_string(...)))
            : [];
        $command = $argv[1] ?? '';

        return in_array($command, [
            'package:discover',
            'config:cache',
            'config:clear',
            'route:cache',
            'route:clear',
            'view:cache',
            'view:clear',
            'key:generate',
            'optimize',
            'optimize:clear',
            'about',
            // reason: the OpenAPI generator/verifier introspect routes only;
            // no database access is needed and the extension guard would
            // otherwise force a Postgres connection at command boot.
            'sta:openapi:generate',
            'sta:openapi:verify',
            // reason: `sta:conformance` drives an HTTP client against an
            // externally-running server (passed via --server). The local
            // pgsql_sta connection is irrelevant to the runner — the
            // server-under-test owns it on its own end (STA-013).
            'sta:conformance',
        ], true);
    }

    private function configPath(string $file): string
    {
        /** @var Application $app */
        $app = $this->app;

        return $app->configPath($file);
    }

    private function databasePath(string $segment): string
    {
        /** @var Application $app */
        $app = $this->app;

        return $app->databasePath($segment.'/sensorthings');
    }

    /**
     * @return array<int, class-string>
     */
    #[Override]
    public function provides(): array
    {
        return [
            AssertsExtensions::class,
            ExtensionGuard::class,
            HttpKernel::class,
        ];
    }
}
