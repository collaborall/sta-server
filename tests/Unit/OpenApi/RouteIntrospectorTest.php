<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\OpenApi\RouteIntrospector;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;

/*
 * STA-012 — RouteIntrospector walks `Route::getRoutes()` for routes named
 * `sensorthings.*` and emits an OpenAPI `paths` block. The tests build a
 * synthetic RouteCollection so they are pure-PHP — no Testbench bootstrap,
 * no service-provider boot.
 */

function staBuildRoute(array $methods, string $uri, string $name): Route
{
    $route = new Route($methods, $uri, ['uses' => 'StubController@stubMethod']);
    $route->name($name);

    return $route;
}

it('builds an entry for each sensorthings.* route', function (): void {
    $routes = new RouteCollection;
    $routes->add(staBuildRoute(['GET'], 'v1.1/Things', 'sensorthings.Things.index'));
    $routes->add(staBuildRoute(['POST'], 'v1.1/Things', 'sensorthings.Things.store'));

    $introspector = new RouteIntrospector(
        routes: $routes,
        entitySchemaNames: ['Thing'],
        routePrefix: 'v1.1',
    );

    $paths = $introspector->build();

    expect($paths)->toHaveKey('/Things');
    expect($paths['/Things'])->toHaveKey('get');
    expect($paths['/Things'])->toHaveKey('post');
});

it('skips routes outside the sensorthings.* namespace', function (): void {
    $routes = new RouteCollection;
    $routes->add(staBuildRoute(['GET'], 'v1.1/Things', 'sensorthings.Things.index'));
    $routes->add(staBuildRoute(['GET'], 'admin', 'admin.dashboard'));

    $introspector = new RouteIntrospector(
        routes: $routes,
        entitySchemaNames: ['Thing'],
        routePrefix: 'v1.1',
    );

    $paths = $introspector->build();

    expect($paths)->toHaveKey('/Things');
    expect($paths)->not->toHaveKey('/admin');
});

it('preserves the OGC parentheses-id grammar in emitted paths', function (): void {
    $routes = new RouteCollection;
    $routes->add(staBuildRoute(['GET'], 'v1.1/Things({id})', 'sensorthings.Things.show'));

    $introspector = new RouteIntrospector(
        routes: $routes,
        entitySchemaNames: ['Thing'],
        routePrefix: 'v1.1',
    );

    $paths = $introspector->build();

    expect($paths)->toHaveKey('/Things({id})');
    expect($paths['/Things({id})'])->toHaveKey('parameters');
});

it('emits a stable operationId from method + route name', function (): void {
    $routes = new RouteCollection;
    $routes->add(staBuildRoute(['GET'], 'v1.1/Things', 'sensorthings.Things.index'));
    $routes->add(staBuildRoute(['DELETE'], 'v1.1/Things({id})', 'sensorthings.Things.destroy'));

    $introspector = new RouteIntrospector(
        routes: $routes,
        entitySchemaNames: ['Thing'],
        routePrefix: 'v1.1',
    );

    $paths = $introspector->build();

    expect($paths['/Things']['get']['operationId'])->toBe('getThingsIndex');
    expect($paths['/Things({id})']['delete']['operationId'])->toBe('deleteThingsDestroy');
});

it('references the entity collection schema on list endpoints', function (): void {
    $routes = new RouteCollection;
    $routes->add(staBuildRoute(['GET'], 'v1.1/Things', 'sensorthings.Things.index'));

    $introspector = new RouteIntrospector(
        routes: $routes,
        entitySchemaNames: ['Thing'],
        routePrefix: 'v1.1',
    );

    $paths = $introspector->build();
    $schemaRef = $paths['/Things']['get']['responses'][200]['content']['application/json']['schema']['$ref'];

    expect($schemaRef)->toBe('#/components/schemas/ThingCollection');
});

it('references the singular schema for nested singleton navigations', function (): void {
    $routes = new RouteCollection;
    $routes->add(staBuildRoute(
        ['GET'],
        'v1.1/Observations({id})/FeatureOfInterest',
        'sensorthings.Observations.FeatureOfInterest.show',
    ));

    $introspector = new RouteIntrospector(
        routes: $routes,
        entitySchemaNames: ['Observation', 'FeatureOfInterest'],
        routePrefix: 'v1.1',
    );

    $paths = $introspector->build();
    $schemaRef = $paths['/Observations({id})/FeatureOfInterest']['get']['responses'][200]['content']['application/json']['schema']['$ref'];

    expect($schemaRef)->toBe('#/components/schemas/FeatureOfInterest');
});

it('references the target entity collection on nested has-many navigations', function (): void {
    $routes = new RouteCollection;
    $routes->add(staBuildRoute(
        ['GET'],
        'v1.1/Things({id})/Locations',
        'sensorthings.Things.Locations.index',
    ));

    $introspector = new RouteIntrospector(
        routes: $routes,
        entitySchemaNames: ['Thing', 'Location'],
        routePrefix: 'v1.1',
    );

    $paths = $introspector->build();
    $schemaRef = $paths['/Things({id})/Locations']['get']['responses'][200]['content']['application/json']['schema']['$ref'];

    expect($schemaRef)->toBe('#/components/schemas/LocationCollection');
});

it('emits requestBody only for write methods', function (): void {
    $routes = new RouteCollection;
    $routes->add(staBuildRoute(['GET'], 'v1.1/Things', 'sensorthings.Things.index'));
    $routes->add(staBuildRoute(['POST'], 'v1.1/Things', 'sensorthings.Things.store'));

    $introspector = new RouteIntrospector(
        routes: $routes,
        entitySchemaNames: ['Thing'],
        routePrefix: 'v1.1',
    );

    $paths = $introspector->build();

    expect($paths['/Things']['get'])->not->toHaveKey('requestBody');
    expect($paths['/Things']['post'])->toHaveKey('requestBody');
});
