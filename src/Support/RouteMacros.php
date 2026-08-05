<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Support;

use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;

/**
 * Registers the `Route::staResource()` macro that wires an OGC SensorThings
 * entity set with the spec's `EntitySet(id)` URL grammar.
 *
 * OGC 15-078r6 § 9.2.3 mandates parentheses-style id selection
 * (`/v1.1/Things(1)`) rather than path-segment style (`/v1.1/Things/1`).
 * Laravel's default `Route::resource()` produces the latter; this macro
 * produces the former by binding routes whose URI literally contains the
 * parentheses with a regex-constrained `{id}` segment.
 *
 * The macro is the single source of truth for the URL grammar — every entity
 * controller (Things, Locations, HistoricalLocations, Datastreams, Sensors,
 * ObservedProperties, Observations, FeaturesOfInterest) is wired through it
 * (see docs/adr/0005-id-parentheses-routing.md).
 */
final class RouteMacros
{
    /**
     * Idempotent — registering twice is a no-op so the package's tests can
     * boot fresh service-provider instances without colliding macro names.
     */
    public static function register(Router $router): void
    {
        if (! $router::hasMacro('staResource')) {
            // reason: Macro closure is bound to the active Router instance at
            // call time (Laravel's macro mechanism rebinds `$this`). PHPStan
            // cannot infer the rebound type inside the closure body, so we
            // perform the wiring here in a static helper that takes the Router
            // explicitly and let the macro forward to it.
            $router::macro('staResource', function (string $entitySet, string $controller): void {
                /** @var Router|RouteRegistrar $router */
                $router = $this;
                RouteMacros::define($router, $entitySet, $controller);
            });
        }

        if (! $router::hasMacro('staNavigation')) {
            // reason: Same macro-rebinding pattern as staResource. Forwards
            // to defineNavigation() so PHPStan can type-check the route
            // wiring against the Router|RouteRegistrar union explicitly.
            $router::macro('staNavigation', function (
                string $fromEntitySet,
                string $toEntitySet,
                string $controller,
                string $controllerMethod = 'index',
                string $routeAction = 'index',
            ): void {
                /** @var Router|RouteRegistrar $router */
                $router = $this;
                RouteMacros::defineNavigation($router, $fromEntitySet, $toEntitySet, $controller, $controllerMethod, $routeAction);
            });
        }
    }

    /**
     * Bind the six canonical OGC entity-set routes.
     *
     * Accepts either the root Router or a RouteRegistrar produced by
     * `Route::group(...)`. Both expose the same fluent `get/post/...`
     * surface for our purposes (Router via __call delegating to a fresh
     * registrar; RouteRegistrar directly).
     *
     * reason: route names are emitted **without** the `sensorthings.` prefix.
     * The package service provider wraps the route loader in a
     * `Route::group(['as' => 'sensorthings.'], ...)` and Laravel concatenates
     * the group prefix with each per-route name. Embedding the prefix here as
     * well would yield `sensorthings.sensorthings.Things.show`, contradicting
     * the contract documented in ADR-0005 (`sensorthings.{Set}.{action}`).
     */
    public static function define(Router|RouteRegistrar $router, string $entitySet, string $controller): void
    {
        $router->get($entitySet, [$controller, 'index'])
            ->name($entitySet.'.index');

        $router->get($entitySet.'({id})', [$controller, 'show'])
            ->where('id', '[0-9]+')
            ->name($entitySet.'.show');

        $router->post($entitySet, [$controller, 'store'])
            ->name($entitySet.'.store');

        $router->patch($entitySet.'({id})', [$controller, 'update'])
            ->where('id', '[0-9]+')
            ->name($entitySet.'.update');

        $router->put($entitySet.'({id})', [$controller, 'replace'])
            ->where('id', '[0-9]+')
            ->name($entitySet.'.replace');

        $router->delete($entitySet.'({id})', [$controller, 'destroy'])
            ->where('id', '[0-9]+')
            ->name($entitySet.'.destroy');
    }

    /**
     * Bind an OGC nested-path route — e.g. `Things({id})/Locations`.
     *
     * OGC 15-078r6 § 9.2.4 mandates that navigation properties surface as
     * sub-paths beneath the parent entity: `GET /v1.1/Things(1)/Locations`
     * returns the Locations associated with Thing 1. This macro registers
     * exactly one action per call so consumers compose the surface
     * deliberately — extending it to `show` (e.g. `Datastreams(7)/Thing`)
     * is a non-breaking addition because `$routeAction` is positional.
     *
     * The controller method and the route-name suffix are decoupled:
     * different navigation paths on the same controller need distinct PHP
     * method names (e.g. LocationController::forThing()), but the route
     * name must follow the OGC-aligned logical action — `.index` for
     * collection paths, `.show` for singleton paths — so consumers can
     * reason in terms of the relation, not the implementation.
     *
     * Route name follows `{From}.{To}.{routeAction}` and is composed with
     * the surrounding group's `as` prefix into
     * `sensorthings.{From}.{To}.{routeAction}` (see
     * docs/adr/0008-nested-path-routing-macro.md). The parent id is
     * constrained to integers to match `staResource` — non-numeric ids
     * yield a routing-layer 404 rather than reaching the controller.
     */
    public static function defineNavigation(
        Router|RouteRegistrar $router,
        string $fromEntitySet,
        string $toEntitySet,
        string $controller,
        string $controllerMethod = 'index',
        string $routeAction = 'index',
    ): void {
        $router->get($fromEntitySet.'({id})/'.$toEntitySet, [$controller, $controllerMethod])
            ->where('id', '[0-9]+')
            ->name($fromEntitySet.'.'.$toEntitySet.'.'.$routeAction);
    }
}
