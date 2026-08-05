<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;

/**
 * Service root capabilities document.
 *
 * Implements OGC 15-078r6 § 9.2.1 — the response to GET /v1.1/ lists every
 * entity set the service exposes, each as { "name": "...", "url": "..." }.
 *
 * The list is derived from the live route table (the `.index` route each
 * `Route::staResource()` registers) rather than a hand-maintained constant, so
 * it can never drift from what the router actually serves. Registering a new
 * entity set — an OGC core set or an RQ3/tasking extension — surfaces it here
 * automatically. This is the same route-introspection contract the OpenAPI
 * generator relies on (see Services/OpenApi/RouteIntrospector).
 *
 * Entity URLs are produced by the shared IotLinkBuilder so the spelling stays
 * stable across the capabilities document, entity self-links, and navigation
 * links (see docs/adr/0004-iot-link-builder-contract.md).
 */
final readonly class CapabilitiesController
{
    /**
     * The eight OGC core entity sets, in the order used by the OGC reference
     * implementations. Any registered set found here is emitted first in this
     * order; extension sets (DeviceModels, TaskingCapabilities, ...) follow in
     * route-registration order. The list is an ordering anchor only — it does
     * not gate what is advertised; the route table decides that.
     *
     * @var list<string>
     */
    private const array OGC_CORE_ORDER = [
        'Things',
        'Locations',
        'HistoricalLocations',
        'Datastreams',
        'Sensors',
        'ObservedProperties',
        'Observations',
        'FeaturesOfInterest',
    ];

    public function __construct(
        private IotLinkBuilder $links,
        private Router $router,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $this->rejectUnsupportedQueryOptions($request);

        $value = array_map(
            fn (string $set): array => [
                'name' => $set,
                'url' => $this->links->collectionLink($set),
            ],
            $this->entitySets(),
        );

        return new JsonResponse(
            data: [
                'value' => $value,
                'serverSettings' => [
                    'conformance' => [
                        // OGC SensorThings API v1.1 conformance class IRIs. The
                        // matrix in docs (OGC-COMPLIANCE.md) tracks which of
                        // these we currently pass. Listing them here makes the
                        // service root self-describing per OGC 15-078r6 §9.2.1.
                        'http://www.opengis.net/spec/iot_sensing/1.1/req/datamodel',
                        'http://www.opengis.net/spec/iot_sensing/1.1/req/resource-path',
                        'http://www.opengis.net/spec/iot_sensing/1.1/req/request-data',
                        'http://www.opengis.net/spec/iot_sensing/1.1/req/create-update-delete',
                    ],
                ],
            ],
            status: 200,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * The entity sets to advertise, ordered OGC core sets first (in the
     * reference-implementation order) then extension sets in route order.
     *
     * @return list<string>
     */
    private function entitySets(): array
    {
        $registered = $this->registeredEntitySets();

        $ordered = array_values(array_filter(
            self::OGC_CORE_ORDER,
            static fn (string $set): bool => in_array($set, $registered, true),
        ));

        foreach ($registered as $set) {
            if (! in_array($set, $ordered, true)) {
                $ordered[] = $set;
            }
        }

        return $ordered;
    }

    /**
     * The top-level entity sets the router currently serves, in registration
     * order. Each `Route::staResource($set, ...)` registers a GET collection
     * route named `sensorthings.{Set}.index`; the single-segment `{Set}`
     * distinguishes those from nested navigation routes
     * (`sensorthings.Things.Locations.index`) and dotted management routes
     * (`sensorthings.connectors.sources.index`), which must not appear here.
     *
     * @return list<string>
     */
    private function registeredEntitySets(): array
    {
        $sets = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $name = $route->getName();

            if ($name === null
                || preg_match('/^sensorthings\.([A-Za-z]+)\.index$/', $name, $matches) !== 1
                || ! in_array('GET', $route->methods(), true)
            ) {
                continue;
            }

            if (! in_array($matches[1], $sets, true)) {
                $sets[] = $matches[1];
            }
        }

        return $sets;
    }

    /**
     * The service root accepts no query options. Anything submitted means
     * the caller has misunderstood the endpoint — return STA-400 rather
     * than silently ignoring it (OGC-COMPLIANCE.md error table).
     */
    private function rejectUnsupportedQueryOptions(Request $request): void
    {
        $reserved = ['$filter', '$expand', '$select', '$orderby', '$top', '$skip', '$count', '$resultFormat'];

        foreach ($reserved as $option) {
            if ($request->query->has($option)) {
                throw BadRequestException::invalidQuery(
                    "Query option '{$option}' is not supported on the service root.",
                    target: $option,
                );
            }
        }
    }
}
