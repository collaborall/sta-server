<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\OpenApi;

use Collaborall\TestbedSensordataServer\Http\Resources\DatastreamResource;
use Collaborall\TestbedSensordataServer\Http\Resources\FeatureOfInterestResource;
use Collaborall\TestbedSensordataServer\Http\Resources\HistoricalLocationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\LocationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservedPropertyResource;
use Collaborall\TestbedSensordataServer\Http\Resources\SensorResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ThingResource;
use Illuminate\Contracts\Routing\Registrar as RouterContract;
use Illuminate\Routing\Router;
use RuntimeException;

/**
 * Orchestrates the OpenAPI 3.1 spec generation pipeline.
 *
 * Stitches together {@see SchemaBuilder} (response shapes from the
 * {@see OpenApiSchemaContract} Resources), {@see RouteIntrospector}
 * (paths from `Route::getRoutes()`) and {@see SpecMerger} (preserving
 * handwritten narrative from the committed spec) into a single document.
 *
 * The generator is pure: callers (the two artisan commands and the
 * verify test) decide whether to write the document to disk.
 */
final readonly class SpecGenerator
{
    /**
     * @var list<class-string<OpenApiSchemaContract>>
     */
    public const array RESOURCES = [
        ThingResource::class,
        LocationResource::class,
        SensorResource::class,
        ObservedPropertyResource::class,
        HistoricalLocationResource::class,
        DatastreamResource::class,
        FeatureOfInterestResource::class,
        ObservationResource::class,
    ];

    public function __construct(
        private RouterContract $router,
        private SpecMerger $merger,
        private string $routePrefix = 'v1.1',
    ) {}

    /**
     * Generate the structural OpenAPI document.
     *
     * @param array<string, mixed> $existing the previously committed spec to merge narrative fields from
     * @return array<string, mixed>
     */
    public function generate(array $existing = []): array
    {
        $schemaBuilder = new SchemaBuilder(self::RESOURCES);
        $schemas = $schemaBuilder->build();

        $entityNames = [];
        foreach (self::RESOURCES as $resource) {
            $entityNames[] = $resource::openApiSchemaName();
        }

        $router = $this->router;
        if (! $router instanceof Router) {
            throw new RuntimeException('SpecGenerator requires the concrete Illuminate Router instance.');
        }

        $introspector = new RouteIntrospector(
            routes: $router->getRoutes(),
            entitySchemaNames: $entityNames,
            routePrefix: $this->routePrefix,
        );

        $paths = $introspector->build();

        $generated = [
            'openapi' => '3.1.0',
            'paths' => $paths,
            'components' => [
                'schemas' => $schemas,
            ],
        ];

        return $this->merger->merge($existing, $generated);
    }
}
