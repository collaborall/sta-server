<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\OpenApi;

use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollectionInterface;

/**
 * Walks the application's registered routes and emits the OpenAPI `paths`
 * structure for the `sensorthings.*` route group.
 *
 * The introspector reads the live `Route::getRoutes()` collection so the
 * spec stays in lockstep with the actual route table at boot time. Only
 * route shape (URI, HTTP method, path parameters, name → operationId) is
 * generated here; response/request body refs are resolved by the calling
 * generator command which knows the entity → schema mapping. Narrative
 * fields (`description`, `summary`, `example`) are preserved from the
 * existing spec by {@see SpecMerger}.
 *
 * The package's URLs follow the OGC parentheses grammar (`/Things(1)`),
 * which is preserved verbatim in the emitted `paths` keys — OpenAPI
 * 3.1 treats path-segment parentheses as literal characters and binds
 * the contained `{id}` segment as a normal path parameter.
 */
final class RouteIntrospector
{
    /**
     * @param array<int, string> $entitySchemaNames list of OGC entity schema names declared by the SchemaBuilder; used to map the route's entity-set segment to a `$ref` target.
     */
    public function __construct(
        private readonly RouteCollectionInterface $routes,
        private readonly array $entitySchemaNames,
        private readonly string $routePrefix = 'v1.1',
    ) {}

    /**
     * Build the `paths` block for the OpenAPI document.
     *
     * Keys are the OGC path templates (e.g. `/Things`, `/Things({id})`,
     * `/Things({id})/Locations`) without the configured route prefix —
     * the prefix lives in the `servers` block. Each path holds one entry
     * per HTTP method registered on it.
     *
     * @return array<string, array<string, mixed>>
     */
    public function build(): array
    {
        $paths = [];

        foreach ($this->routes->getRoutes() as $route) {
            $name = $route->getName();
            if ($name === null || ! str_starts_with($name, 'sensorthings.')) {
                continue;
            }

            // The arbitrary-depth resource-path resolver is a single catch-all
            // route (`sensorthings.resourcePath`) that stands in for the whole
            // OGC navigation-chaining grammar. Documenting `/{resourcePath}` as
            // an operation would mislead spec consumers — the navigation
            // topology is described by the per-entity navigation links instead.
            if ($name === 'sensorthings.resourcePath') {
                continue;
            }

            $uri = $this->normaliseUri($route->uri());
            $methods = $this->httpMethods($route);
            $operationBaseId = substr($name, strlen('sensorthings.'));

            foreach ($methods as $method) {
                $paths[$uri] ??= [];

                // reason: a route with multiple HTTP verbs (rare for STA but
                // possible if the router gets reconfigured) would otherwise
                // overwrite the prior method's entry. Preserve insertion order.
                $paths[$uri][$method] = $this->operation(
                    method: $method,
                    operationId: $this->operationId($method, $operationBaseId),
                    uri: $uri,
                    name: $name,
                );
            }

            if ($this->hasPathParameters($uri) && ! isset($paths[$uri]['parameters'])) {
                $paths[$uri]['parameters'] = $this->pathParameters($uri);
            }
        }

        ksort($paths);

        return $paths;
    }

    /**
     * Strip the configured prefix (default `v1.1`) so the emitted paths
     * align with the `servers.url` base URL.
     */
    private function normaliseUri(string $uri): string
    {
        $normalised = $uri;
        if (str_starts_with($normalised, $this->routePrefix.'/')) {
            $normalised = substr($normalised, strlen($this->routePrefix) + 1);
        } elseif ($normalised === $this->routePrefix) {
            $normalised = '';
        }

        if (! str_starts_with($normalised, '/')) {
            $normalised = '/'.$normalised;
        }

        return $normalised;
    }

    /**
     * @return list<string>
     */
    private function httpMethods(Route $route): array
    {
        $result = [];
        foreach ($route->methods() as $method) {
            if (! is_string($method)) {
                continue;
            }
            $lower = strtolower($method);
            if ($lower !== 'head') {
                $result[] = $lower;
            }
        }

        return $result;
    }

    /**
     * Map an HTTP verb + route name into a stable operationId.
     *
     * OperationId pattern is `<verb><RouteNameInPascalCase>` — the verb
     * disambiguates list/create/update/replace/delete sharing one route name
     * segment in the OGC grammar.
     */
    private function operationId(string $method, string $operationBase): string
    {
        $parts = explode('.', $operationBase);
        $studly = '';
        foreach ($parts as $part) {
            $studly .= ucfirst($part);
        }

        return $method.$studly;
    }

    /**
     * @return array<string, mixed>
     */
    private function operation(string $method, string $operationId, string $uri, string $name): array
    {
        if (isset(self::MANAGEMENT_OPERATIONS[$name])) {
            return $this->managementOperationFromSpec($operationId, self::MANAGEMENT_OPERATIONS[$name]);
        }

        $managementSchema = self::MANAGEMENT_ROUTES[$name] ?? null;
        if ($managementSchema !== null) {
            return $this->managementOperation($operationId, $managementSchema);
        }

        $entitySet = $this->extractEntitySet($name);
        $isCollection = $this->isCollectionPath($uri);
        $singularSchema = $this->singularSchemaFor($entitySet);

        $operation = [
            'operationId' => $operationId,
            'tags' => $entitySet === null ? ['Capabilities'] : [$entitySet],
        ];

        $operation['responses'] = $this->buildResponses(
            method: $method,
            entitySet: $entitySet,
            isCollection: $isCollection,
            singularSchema: $singularSchema,
        );

        if (in_array($method, ['post', 'patch', 'put'], true) && $singularSchema !== null) {
            $operation['requestBody'] = [
                'required' => true,
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/'.$singularSchema.'Write'],
                    ],
                ],
            ];
        }

        return $operation;
    }

    /**
     * Build the OpenAPI operation block for a non-entity management
     * endpoint. The structural shape (operationId, tags, response refs)
     * is generated; narrative fields (description, summary, examples)
     * are merged in from the committed spec by {@see SpecMerger}.
     *
     * Endpoints listed in {@see MANAGEMENT_DEGRADED_ROUTES} also emit
     * a 503 response referencing the matching `*Degraded` schema. The
     * stats endpoint (STA-042) has a 200-only contract per spec §2;
     * health (STA-041) has 200 + 503 per spec §1.
     *
     * @return array<string, mixed>
     */
    private function managementOperation(string $operationId, string $baseSchema): array
    {
        $responses = [
            200 => $this->jsonResponse(['$ref' => '#/components/schemas/'.$baseSchema]),
        ];

        if (in_array($baseSchema, self::MANAGEMENT_DEGRADED_ROUTES, true)) {
            $responses[503] = $this->jsonResponse(['$ref' => '#/components/schemas/'.$baseSchema.'Degraded']);
        }

        return [
            'operationId' => $operationId,
            'tags' => ['Management'],
            'responses' => $responses,
        ];
    }

    /**
     * Build a management operation from an explicit response descriptor.
     *
     * Used by the conformance HTTP wrapper (STA-043) whose four routes
     * each have a different shape:
     *   - 202 + JSON body (POST runs)
     *   - 200 + JSON list/detail (GET runs, GET runs/{id})
     *   - 200 + text/html + 404 (GET runs/{id}/report.html)
     *
     * The simple Health/Stats path stays on {@see managementOperation}
     * (200 + optional 503) so existing tests do not move.
     *
     * @param array{
     *   responses: array<int, array{schema?: string, contentType?: string}>,
     *   requestBody?: array{schema: string}
     * } $spec
     * @return array<string, mixed>
     */
    private function managementOperationFromSpec(string $operationId, array $spec): array
    {
        $responses = [];
        foreach ($spec['responses'] as $status => $response) {
            $contentType = $response['contentType'] ?? 'application/json';
            $schema = $response['schema'] ?? null;

            if ($schema === null) {
                // 404 / no-body — emit an empty content block; OpenAPI
                // permits responses with no content for error states.
                $responses[$status] = [
                    'content' => [
                        $contentType => [
                            'schema' => ['$ref' => '#/components/schemas/Error'],
                        ],
                    ],
                ];

                continue;
            }

            $responses[$status] = [
                'content' => [
                    $contentType => [
                        'schema' => ['$ref' => '#/components/schemas/'.$schema],
                    ],
                ],
            ];
        }

        $operation = [
            'operationId' => $operationId,
            'tags' => ['Management'],
            'responses' => $responses,
        ];

        if (isset($spec['requestBody'])) {
            $operation['requestBody'] = [
                'required' => false,
                'content' => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/'.$spec['requestBody']['schema']],
                    ],
                ],
            ];
        }

        return $operation;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function buildResponses(
        string $method,
        ?string $entitySet,
        bool $isCollection,
        ?string $singularSchema,
    ): array {
        $errorRef = ['$ref' => '#/components/schemas/Error'];

        if ($entitySet === null) {
            // root capabilities route
            return [
                200 => $this->jsonResponse(['$ref' => '#/components/schemas/Capabilities']),
                400 => $this->jsonResponseRef($errorRef),
            ];
        }

        $responses = [];
        $entitySchema = $singularSchema ?? $entitySet;

        switch ($method) {
            case 'get':
                if ($isCollection) {
                    $responses[200] = $this->jsonResponse([
                        '$ref' => '#/components/schemas/'.$entitySchema.'Collection',
                    ]);
                } else {
                    $responses[200] = $this->jsonResponse([
                        '$ref' => '#/components/schemas/'.$entitySchema,
                    ]);
                    $responses[404] = $this->jsonResponseRef($errorRef);
                }
                $responses[400] = $this->jsonResponseRef($errorRef);
                break;
            case 'post':
                $responses[201] = $this->jsonResponse([
                    '$ref' => '#/components/schemas/'.$entitySchema,
                ]);
                $responses[422] = $this->jsonResponseRef($errorRef);
                break;
            case 'patch':
            case 'put':
                $responses[200] = $this->jsonResponse([
                    '$ref' => '#/components/schemas/'.$entitySchema,
                ]);
                $responses[404] = $this->jsonResponseRef($errorRef);
                $responses[422] = $this->jsonResponseRef($errorRef);
                break;
            case 'delete':
                $responses[200] = $this->jsonResponse([
                    'type' => 'object',
                    'required' => ['@iot.id'],
                    'properties' => [
                        '@iot.id' => ['type' => 'integer'],
                    ],
                ]);
                $responses[404] = $this->jsonResponseRef($errorRef);
                break;
        }

        return $responses;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    private function jsonResponse(array $schema): array
    {
        return [
            'content' => [
                'application/json' => [
                    'schema' => $schema,
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $ref
     * @return array<string, mixed>
     */
    private function jsonResponseRef(array $ref): array
    {
        return [
            'content' => [
                'application/json' => [
                    'schema' => $ref,
                ],
            ],
        ];
    }

    /**
     * Non-entity management endpoints (docs/management-api-spec.md). The
     * introspector handles each with bespoke response refs in
     * {@see buildResponses()} so the generator stays in sync with the
     * route table without ever inventing entity schemas for them.
     *
     * @var array<string, string>
     */
    private const array MANAGEMENT_ROUTES = [
        'sensorthings.health' => 'Health',
        'sensorthings.stats' => 'Stats',
    ];

    /**
     * Management endpoints whose response shape includes a 503-degraded
     * variant. `health` does (a single failed check flips the status);
     * `stats` does not (per spec §2 it is 200-only, with errors bubbling
     * as 500 via the UnexpectedException renderer).
     *
     * @var list<string>
     */
    private const array MANAGEMENT_DEGRADED_ROUTES = [
        'Health',
    ];

    /**
     * Per-route response descriptors for management endpoints whose
     * shape does not fit the simple 200 + optional 503 pattern handled
     * by {@see MANAGEMENT_ROUTES}. The conformance HTTP wrapper
     * (STA-043) lives here because each of its four routes has a
     * different status-code + content-type matrix:
     *
     *   POST /conformance/runs                → 202 ConformanceRunQueued
     *   GET  /conformance/runs                → 200 ConformanceRunList
     *   GET  /conformance/runs/{id}           → 200 ConformanceRunDetail + 404
     *   GET  /conformance/runs/{id}/report.html → 200 text/html + 404
     *
     * Per ADR-0018, conformance is **not** added to
     * {@see MANAGEMENT_DEGRADED_ROUTES}: none of the routes carries a
     * `degraded` shape (failures bubble through the OGC error envelope
     * as 400 / 403 / 404 / 500). The exclusion is deliberate.
     *
     * @var array<string, array{
     *   responses: array<int, array{schema?: string, contentType?: string}>,
     *   requestBody?: array{schema: string}
     * }>
     */
    private const array MANAGEMENT_OPERATIONS = [
        'sensorthings.conformance.store' => [
            'responses' => [
                202 => ['schema' => 'ConformanceRunQueued'],
                400 => ['schema' => 'Error'],
            ],
            'requestBody' => ['schema' => 'ConformanceRunRequest'],
        ],
        'sensorthings.conformance.index' => [
            'responses' => [
                200 => ['schema' => 'ConformanceRunList'],
                400 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.conformance.show' => [
            'responses' => [
                200 => ['schema' => 'ConformanceRunDetail'],
                404 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.conformance.report' => [
            'responses' => [
                200 => ['contentType' => 'text/html'],
                404 => ['schema' => 'Error'],
            ],
        ],
        // Management API §9 — live server-config read/write (E-9.1/E-9.2).
        // GET returns the full snake_case mirror; POST accepts a sparse,
        // runtime-editable patch and echoes the freshly-applied snapshot.
        'sensorthings.config.show' => [
            'responses' => [
                200 => ['schema' => 'ServerConfig'],
            ],
        ],
        'sensorthings.config.update' => [
            'responses' => [
                200 => ['schema' => 'ServerConfig'],
                400 => ['schema' => 'Error'],
            ],
            'requestBody' => ['schema' => 'ServerConfigUpdate'],
        ],
        // Management API §11 — on-prem STA Connector admin-API proxy. Every
        // route relays the connector's `/admin/*` JSON body verbatim, so the
        // 200 body is a free-form passthrough (`ConnectorAdminResponse`). A
        // 404 is an unknown/unconfigured connector; a 502 is a connector-level
        // or transport failure (STA-502-CONNECTOR). Both use the OGC Error
        // envelope. The connector's own non-2xx responses are relayed with
        // their upstream status, so the matrix below lists the proxy-level
        // outcomes only.
        'sensorthings.connectors.info' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.health' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.queue' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.quarantine' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.runs.stats' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.runs.index' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.runs.show' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.sources.index' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.sources.logs' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.sources.runs' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
        'sensorthings.connectors.sources.show' => [
            'responses' => [
                200 => ['schema' => 'ConnectorAdminResponse'],
                404 => ['schema' => 'Error'],
                502 => ['schema' => 'Error'],
            ],
        ],
    ];

    /**
     * Extract the responded-on entity-set segment from a route name.
     *
     * `sensorthings.Things.index` → `Things` (the only set).
     * `sensorthings.Things.Locations.index` → `Locations` (the navigation target).
     * `sensorthings.Observations.FeatureOfInterest.show` → `FeatureOfInterest`.
     * `sensorthings.capabilities` → null (service root).
     * `sensorthings.health` → null (management endpoint, handled separately).
     */
    private function extractEntitySet(string $name): ?string
    {
        $base = substr($name, strlen('sensorthings.'));
        $parts = explode('.', $base);
        if ($parts[0] === 'capabilities') {
            return null;
        }
        if (array_key_exists($name, self::MANAGEMENT_ROUTES)) {
            return null;
        }

        // For nested paths the second segment is the target entity set;
        // for top-level paths it's the action (index/show/store/...).
        if (count($parts) >= 3 && ! in_array($parts[1], ['index', 'show', 'store', 'update', 'replace', 'destroy'], true)) {
            return $parts[1];
        }

        return $parts[0];
    }

    /**
     * The schema name (singular) for a route. Collection paths still
     * reference the singular schema in their `items` $ref via the
     * SchemaBuilder-generated `<Name>Collection` envelope.
     */
    private function singularSchemaFor(?string $entitySet): ?string
    {
        if ($entitySet === null) {
            return null;
        }

        $map = [
            'Things' => 'Thing',
            'Locations' => 'Location',
            'Sensors' => 'Sensor',
            'ObservedProperties' => 'ObservedProperty',
            'HistoricalLocations' => 'HistoricalLocation',
            'Datastreams' => 'Datastream',
            'FeaturesOfInterest' => 'FeatureOfInterest',
            'FeatureOfInterest' => 'FeatureOfInterest',
            'Observations' => 'Observation',
        ];

        if (isset($map[$entitySet]) && in_array($map[$entitySet], $this->entitySchemaNames, true)) {
            return $map[$entitySet];
        }

        return null;
    }

    /**
     * Collection paths end with an entity-set segment (`/Things`, or
     * `/Things({id})/Locations`). Singleton paths end either with `({id})`
     * (entity-by-id) or with a singular relation segment such as
     * `/FeatureOfInterest` after `/Observations({id})`. The set of singular
     * relation tail segments is closed and known statically from the OGC
     * navigation table.
     */
    private function isCollectionPath(string $uri): bool
    {
        if (str_ends_with($uri, '({id})')) {
            return false;
        }

        return array_all($this->singularNavigationTails, fn ($tail): bool => ! str_ends_with($uri, '/'.$tail));
    }

    /**
     * @var list<string> OGC navigation property names that resolve to a
     *                   single related entity rather than a collection.
     */
    private array $singularNavigationTails = [
        'Thing',
        'Sensor',
        'ObservedProperty',
        'FeatureOfInterest',
    ];

    private function hasPathParameters(string $uri): bool
    {
        return str_contains($uri, '{id}');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function pathParameters(string $uri): array
    {
        if (! str_contains($uri, '{id}')) {
            return [];
        }

        // reason: conformance run ids are UUIDs (ADR-0018, STA-043);
        // the OGC entity ids are integers per spec § 9.2.4. Branch on
        // the path prefix so the OpenAPI parameter declaration matches
        // the actual id type — a client validator picking up the spec
        // would reject UUIDs against an integer schema.
        if (str_starts_with($uri, '/conformance/')) {
            return [[
                'in' => 'path',
                'name' => 'id',
                'required' => true,
                'schema' => [
                    'type' => 'string',
                    'format' => 'uuid',
                ],
            ]];
        }

        return [[
            'in' => 'path',
            'name' => 'id',
            'required' => true,
            'schema' => [
                'type' => 'integer',
                'minimum' => 1,
            ],
        ]];
    }
}
