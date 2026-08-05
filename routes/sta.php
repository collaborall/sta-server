<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Http\Controllers\AuthController;
use Collaborall\TestbedSensordataServer\Http\Controllers\CapabilitiesController;
use Collaborall\TestbedSensordataServer\Http\Controllers\ConfigurationController;
use Collaborall\TestbedSensordataServer\Http\Controllers\ConformanceController;
use Collaborall\TestbedSensordataServer\Http\Controllers\ConnectorProxyController;
use Collaborall\TestbedSensordataServer\Http\Controllers\DatastreamController;
use Collaborall\TestbedSensordataServer\Http\Controllers\DeviceModelController;
use Collaborall\TestbedSensordataServer\Http\Controllers\DeviceSecretController;
use Collaborall\TestbedSensordataServer\Http\Controllers\FeatureOfInterestController;
use Collaborall\TestbedSensordataServer\Http\Controllers\HealthController;
use Collaborall\TestbedSensordataServer\Http\Controllers\HistoricalLocationController;
use Collaborall\TestbedSensordataServer\Http\Controllers\LocationController;
use Collaborall\TestbedSensordataServer\Http\Controllers\ObservationAggregateController;
use Collaborall\TestbedSensordataServer\Http\Controllers\ObservationController;
use Collaborall\TestbedSensordataServer\Http\Controllers\ObservedPropertyController;
use Collaborall\TestbedSensordataServer\Http\Controllers\ResourcePathController;
use Collaborall\TestbedSensordataServer\Http\Controllers\SensorController;
use Collaborall\TestbedSensordataServer\Http\Controllers\ServerConfigController;
use Collaborall\TestbedSensordataServer\Http\Controllers\StatsController;
use Collaborall\TestbedSensordataServer\Http\Controllers\TaskController;
use Collaborall\TestbedSensordataServer\Http\Controllers\TaskingCapabilityController;
use Collaborall\TestbedSensordataServer\Http\Controllers\ThingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| SensorThings API v1.1 routes
|--------------------------------------------------------------------------
|
| Loaded by SensorThingsServiceProvider under the configured prefix
| (default 'v1.1'). The host application is expected to wrap this group in
| its own auth + gate middleware — the package does not bind auth here so
| that the host application can compose its own pipeline.
|
| Entity routing uses the OGC parentheses grammar (Things(1)) provided by
| the Route::staResource() macro registered by RouteMacros. See
| docs/adr/0005-id-parentheses-routing.md.
|
| OGC 15-078r6 § 9.2.1 — service root capabilities document.
| OGC 15-078r6 § 8.2.1 — Thing entity.
*/

// CORS preflight catch-all. Laravel's auto-OPTIONS handler responds before
// any route-group middleware (since no OPTIONS route matches), which means
// `HandleCors` never gets to add the Allow-Origin header. Registering an
// explicit OPTIONS catch-all forces the group's middleware stack to run;
// `HandleCors::handle` then short-circuits with the 204 + CORS headers.
Route::options('{any}', static fn () => response('', 204))->where('any', '.*')->name('cors.preflight');

Route::get('/', CapabilitiesController::class)->name('capabilities');

/*
| Auth (Sanctum) — portal login + token CRUD.
|
| `auth.login` is the bootstrap endpoint and MUST be reachable without an
| auth context. The host application contributes its `auth_middleware`
| (and the integration's `StaGate`) via config('sensorthings.middleware')
| at the package route-group level, so we mark login with
| `withoutMiddleware(...)` against both the configured guard string and
| the integration gate FQCN. The remaining auth-routes attach
| `auth:sanctum` explicitly so $request->user() is populated regardless
| of whether the host wired Sanctum into the global STA pipeline.
|
| The integration StaGate keys off route names in its BYPASS_ROUTES
| constant; `sensorthings.auth.login` should be added there as part of
| the host-side wiring rollout.
*/
$authMiddlewareExclusion = (string) config('sensorthings.auth_middleware', 'auth:sanctum');
Route::post('/auth/login', [AuthController::class, 'login'])
    ->withoutMiddleware([$authMiddlewareExclusion, 'App\\Modules\\SensorThings\\Http\\Middleware\\StaGate'])
    ->name('auth.login');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::get('/auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::get('/auth/tokens', [AuthController::class, 'listTokens'])->name('auth.tokens.index');
    Route::post('/auth/tokens', [AuthController::class, 'createToken'])->name('auth.tokens.store');
    Route::delete('/auth/tokens/{id}', [AuthController::class, 'revokeToken'])
        ->where('id', '[0-9]+')
        ->name('auth.tokens.destroy');
});

// Management API §1 — self-describing health probe (docs/management-api-spec.md
// §1, ADR-0019). The route lives in the same route group as the OGC entity
// sets so it inherits the host's `auth_middleware` entry from
// `config('sensorthings.middleware')`. The integration's `StaGate`
// middleware skips this route by name (`sensorthings.health`) so a portal
// can probe the server without holding the `sta.read` ability.
Route::get('/health', HealthController::class)->name('health');

// Management API §2 — quick stats for portal dashboards (docs/management-api-spec.md
// §2, ADR-0020). Unlike `/health`, this route stays **inside** the host's
// `sta.read` gate — row counts can be sensitive operational data, so the
// integration's `StaGate` middleware does NOT list `sensorthings.stats` in
// its `BYPASS_ROUTES` constant. A caller without `sta.read` gets a 403 via
// the OGC error envelope.
Route::get('/stats', StatsController::class)->name('stats');

// Management API §3 — HTTP wrapper around the ADR-0016 sta:conformance CLI
// (docs/management-api-spec.md §3, ADR-0018). The four routes share a name
// prefix `sensorthings.conformance.*` so the OpenAPI introspector keys on a
// single MANAGEMENT_ROUTES entry per route. All four stay INSIDE the host's
// `StaGate` middleware: POST is gated `sta.write`, the three GETs are gated
// `sta.read`. None of them is on the `BYPASS_ROUTES` list — the portal
// always has an auth context when calling these.
Route::post('/conformance/runs', [ConformanceController::class, 'store'])->name('conformance.store');
Route::get('/conformance/runs', [ConformanceController::class, 'index'])->name('conformance.index');
Route::get('/conformance/runs/{id}', [ConformanceController::class, 'show'])
    ->where('id', '[0-9a-fA-F-]+')
    ->name('conformance.show');
Route::get('/conformance/runs/{id}/report.html', [ConformanceController::class, 'report'])
    ->where('id', '[0-9a-fA-F-]+')
    ->name('conformance.report');

// Management API §9 — live server-config read/write for the portal Config-tab
// (docs/management-api-spec.md §9). Both
// routes stay INSIDE the host's `StaGate`: GET is gated `sta.read`, POST is
// gated `sta.write`. Neither is on the `BYPASS_ROUTES` list — the portal
// always has an auth context here. The route names `sensorthings.config.*`
// match the OpenAPI introspector's per-route MANAGEMENT_ROUTES convention.
Route::get('/config', [ServerConfigController::class, 'show'])->name('config.show');
Route::post('/config', [ServerConfigController::class, 'update'])->name('config.update');

// Management API §11 — server-side proxy for an on-prem STA Connector's
// `/admin/*` management API (docs/management-api-spec.md §11). The portal
// reads a connector THROUGH this server so the connector's admin token stays
// server-side (config/sensorthings.php `connectors.*`) and never reaches the
// browser. `{connectorId}` is the connector Thing's `name`.
//
// All routes are READS and stay INSIDE the host's `StaGate` (gated
// `sta.read`); none is on the gate's `BYPASS_ROUTES` list, so a caller
// without `sta.read` gets a 403 via the OGC envelope, exactly like `/stats`.
// The route names are `sensorthings.connectors.*`.
//
// Ordering is load-bearing: the literal `/runs/stats` is declared BEFORE the
// `/runs/{id}` wildcard, and `/sources/{name}/logs` + `/sources/{name}/runs`
// BEFORE the bare `/sources/{name}`, so the specific paths win. `{connectorId}`
// and `{name}` use the default `[^/]+` segment match, which already admits
// hyphens (e.g. `sta-connector1`, `modbus-pomp-a`).
Route::prefix('/connectors/{connectorId}')->name('connectors.')->group(function (): void {
    // `/info` forwards WITHOUT a bearer — the connector serves it ungated.
    Route::get('/info', [ConnectorProxyController::class, 'info'])->name('info');
    Route::get('/health', [ConnectorProxyController::class, 'health'])->name('health');
    Route::get('/queue', [ConnectorProxyController::class, 'queue'])->name('queue');
    Route::get('/quarantine', [ConnectorProxyController::class, 'quarantine'])->name('quarantine');

    // Literal `/runs/stats` MUST precede the `/runs/{id}` wildcard below.
    Route::get('/runs/stats', [ConnectorProxyController::class, 'runsStats'])->name('runs.stats');
    Route::get('/runs', [ConnectorProxyController::class, 'runs'])->name('runs.index');
    Route::get('/runs/{id}', [ConnectorProxyController::class, 'run'])->name('runs.show');

    // Specific `/sources/{name}/...` sub-paths MUST precede the bare
    // `/sources/{name}` so a request for `.../logs` does not resolve `{name}`
    // to `<name>/logs`.
    Route::get('/sources', [ConnectorProxyController::class, 'sources'])->name('sources.index');
    Route::get('/sources/{name}/logs', [ConnectorProxyController::class, 'sourceLogs'])->name('sources.logs');
    Route::get('/sources/{name}/runs', [ConnectorProxyController::class, 'sourceRuns'])->name('sources.runs');
    Route::get('/sources/{name}', [ConnectorProxyController::class, 'source'])->name('sources.show');

    // CONN-2 source provisioning (management-api-spec.md §1.2). Unsafe verbs →
    // host StaGate gates these `sta.write`. The lifecycle `:action` paths use a
    // slash on this side and are mapped to the connector's colon syntax in the
    // controller. The literal lifecycle sub-paths are declared BEFORE the bare
    // `{name}` write routes for the same reason the read sub-paths are.
    Route::post('/sources', [ConnectorProxyController::class, 'createSource'])->name('sources.create');
    Route::post('/sources/{name}/start', [ConnectorProxyController::class, 'startSource'])->name('sources.start');
    Route::post('/sources/{name}/stop', [ConnectorProxyController::class, 'stopSource'])->name('sources.stop');
    Route::post('/sources/{name}/test-run', [ConnectorProxyController::class, 'testRunSource'])->name('sources.test-run');
    Route::post('/sources/{name}/resync', [ConnectorProxyController::class, 'resyncSource'])->name('sources.resync');
    Route::put('/sources/{name}', [ConnectorProxyController::class, 'replaceSource'])->name('sources.replace');
    Route::patch('/sources/{name}', [ConnectorProxyController::class, 'patchSource'])->name('sources.patch');
    Route::delete('/sources/{name}', [ConnectorProxyController::class, 'deleteSource'])->name('sources.delete');
});

Route::staResource('Things', ThingController::class);
Route::staResource('Locations', LocationController::class);
// OGC 15-078r6 § 8.2.5 — Sensor entity. Standalone; Datastream (STA-005)
// holds the FK in the other direction.
Route::staResource('Sensors', SensorController::class);
// OGC 15-078r6 § 8.2.6 — ObservedProperty entity. Standalone; Datastream
// (STA-005) holds the FK in the other direction.
Route::staResource('ObservedProperties', ObservedPropertyController::class);
// OGC 15-078r6 § 8.2.3 — HistoricalLocation entity. Mutation trigger lives
// on the `thing_locations` pivot observer (see docs/adr/0009).
Route::staResource('HistoricalLocations', HistoricalLocationController::class);
// OGC 15-078r6 § 8.2.4 — Datastream entity. Pivot entity linking
// Thing × Sensor × ObservedProperty; carries the FK that lets Observations
// (STA-008) land on a Datastream.
Route::staResource('Datastreams', DatastreamController::class);
// OGC 15-078r6 § 8.2.8 — FeatureOfInterest entity. The two OGC navigation
// paths bound to Observation are wired below (STA-008 lands the entity):
//   - `Observations({id})/FeatureOfInterest` (singleton, inverse navigation)
//   - `FeaturesOfInterest({id})/Observations` (collection navigation)
Route::staResource('FeaturesOfInterest', FeatureOfInterestController::class);
// OGC 15-078r6 § 8.2.7 — Observation entity. Highest-volume entity in the
// API, backed by a TimescaleDB hypertable (ADR-0011).
Route::staResource('Observations', ObservationController::class);

// Management API §10 — observation aggregation / downsampling for charting
// clients (docs/management-api-spec.md §10, ADR-0022). Lowercase path avoids
// collision with the OGC `Observations` entity set. Stays inside the host's
// `sta.read` gate — the StaGate middleware does NOT bypass this route.
Route::get('/observations/aggregate', ObservationAggregateController::class)->name('observations.aggregate');

// OGC 15-078r6 § 8.2.1.1 — Thing↔Location nested navigation path.
// Route::staNavigation is the contract for the six nested paths that follow
// in STA-005..STA-009 (see docs/adr/0008-nested-path-routing-macro.md).
Route::staNavigation('Things', 'Locations', LocationController::class, 'forThing', 'index');
// OGC 15-078r6 § 8.2.1.1 — inverse Location→Things collection. LocationResource
// advertises `Things@iot.navigationLink`; without this route the link 405s.
Route::staNavigation('Locations', 'Things', ThingController::class, 'forLocation', 'index');
// OGC 15-078r6 § 9.2.6 — deep-insert: POST a Location under a Thing creates the
// Location and links it to the Thing (firing the § 8.2.3 HistoricalLocation
// trigger via the thing_locations pivot observer). Without this route a client
// posting to Things({id})/Locations gets a 405 on a standard STA create path.
Route::post('Things({id})/Locations', [LocationController::class, 'storeForThing'])
    ->where('id', '[0-9]+')
    ->name('Things.Locations.store');
// OGC 15-078r6 § 8.2.3 — Thing→HistoricalLocations and Location→HistoricalLocations
// navigation paths. Second adopter of Route::staNavigation (ADR-0008).
Route::staNavigation('Things', 'HistoricalLocations', HistoricalLocationController::class, 'forThing', 'index');
Route::staNavigation('Locations', 'HistoricalLocations', HistoricalLocationController::class, 'forLocation', 'index');
// OGC 15-078r6 § 8.2.3 — the navigations OUT of a HistoricalLocation. The
// HistoricalLocationResource advertises `Thing@iot.navigationLink` (singleton)
// and `Locations@iot.navigationLink` (collection); both must resolve.
Route::staNavigation('HistoricalLocations', 'Thing', ThingController::class, controllerMethod: 'forHistoricalLocation', routeAction: 'show');
Route::staNavigation('HistoricalLocations', 'Locations', LocationController::class, 'forHistoricalLocation', 'index');
// OGC 15-078r6 § 8.2.4 — Things → Datastreams, Sensors → Datastreams and
// ObservedProperties → Datastreams nested navigation paths. Third adopter
// of Route::staNavigation (ADR-0008).
Route::staNavigation('Things', 'Datastreams', DatastreamController::class, 'forThing', 'index');
Route::staNavigation('Sensors', 'Datastreams', DatastreamController::class, 'forSensor', 'index');
Route::staNavigation('ObservedProperties', 'Datastreams', DatastreamController::class, 'forObservedProperty', 'index');
// OGC 15-078r6 § 8.2.7 — Observation nested navigation. The
// `FeaturesOfInterest({id})/Observations` collection and the inverse
// singleton `Observations({id})/FeatureOfInterest` are the first adopters
// of the ADR-0008 singleton-`'show'` macro shape. Datastream→Observations
// is the dominant client path.
Route::staNavigation('Datastreams', 'Observations', ObservationController::class, 'forDatastream', 'index');
// OGC 15-078r6 § 9.2.6 — POST under a Datastream creates an Observation linked
// to it (parent id from the URL). The dominant ingestion path; without this
// route a client posting to Datastreams({id})/Observations gets a 405 on a
// standard STA create path. Mirrors the Things/Locations precedent above.
Route::post('Datastreams({id})/Observations', [ObservationController::class, 'storeForDatastream'])
    ->where('id', '[0-9]+')
    ->name('Datastreams.Observations.store');
Route::staNavigation('FeaturesOfInterest', 'Observations', ObservationController::class, 'forFeatureOfInterest', 'index');
Route::staNavigation('Observations', 'FeatureOfInterest', FeatureOfInterestController::class, controllerMethod: 'forObservation', routeAction: 'show');
// OGC 15-078r6 § 8.2.7 — the singleton navigation OUT of an Observation to its
// parent Datastream. The ObservationResource advertises
// `Datastream@iot.navigationLink`, so the link the server hands out must
// resolve rather than 405.
Route::staNavigation('Observations', 'Datastream', DatastreamController::class, controllerMethod: 'forObservation', routeAction: 'show');

// OGC 15-078r6 § 8.2.4 — singleton navigations OUT of a Datastream. The
// DatastreamResource advertises Thing/Sensor/ObservedProperty navigation
// links, so each needs a `'show'` route or clients hit a 405 on a link the
// server itself handed them.
Route::staNavigation('Datastreams', 'Thing', ThingController::class, controllerMethod: 'forDatastream', routeAction: 'show');
Route::staNavigation('Datastreams', 'Sensor', SensorController::class, controllerMethod: 'forDatastream', routeAction: 'show');
Route::staNavigation('Datastreams', 'ObservedProperty', ObservedPropertyController::class, controllerMethod: 'forDatastream', routeAction: 'show');

// RQ3 device-registration entities (references/RQ3-SPEC.md §1.8).
Route::staResource('DeviceModels', DeviceModelController::class);
Route::staResource('Configurations', ConfigurationController::class);
Route::staResource('DeviceSecrets', DeviceSecretController::class);
Route::staResource('TaskingCapabilities', TaskingCapabilityController::class);
Route::staResource('Tasks', TaskController::class);

// RQ3 nested navigation paths.
Route::staNavigation('DeviceModels', 'Sensors', DeviceModelController::class, 'sensorsForDeviceModel', 'index');
Route::staNavigation('DeviceModels', 'Configurations', DeviceModelController::class, 'configurationsForDeviceModel', 'index');
Route::staNavigation('Things', 'Configurations', ConfigurationController::class, 'configurationsForThing', 'index');
Route::staNavigation('Things', 'DeviceSecrets', DeviceSecretController::class, 'secretsForThing', 'index');
Route::staNavigation('Things', 'TaskingCapabilities', TaskingCapabilityController::class, 'capabilitiesForThing', 'index');
Route::staNavigation('Things', 'ControlledDevices', ThingController::class, 'controlledDevicesForThing', 'index');
Route::staNavigation('Things', 'ControllingConnector', ThingController::class, controllerMethod: 'controllingConnectorForThing', routeAction: 'show');
Route::staNavigation('TaskingCapabilities', 'Tasks', TaskController::class, 'tasksForCapability', 'index');

// RQ3 inverse navigations — each entity below advertises a navigation link
// back to its parent, so each needs its own route or the advertised link 405s.
Route::staNavigation('DeviceModels', 'CompatibleConnectorModels', DeviceModelController::class, 'compatibleConnectorModelsForDeviceModel', 'index');
Route::staNavigation('Configurations', 'DeviceModel', DeviceModelController::class, controllerMethod: 'forConfiguration', routeAction: 'show');
Route::staNavigation('Configurations', 'Thing', ThingController::class, controllerMethod: 'forConfiguration', routeAction: 'show');
Route::staNavigation('DeviceSecrets', 'Thing', ThingController::class, controllerMethod: 'forDeviceSecret', routeAction: 'show');
Route::staNavigation('TaskingCapabilities', 'Thing', ThingController::class, controllerMethod: 'forTaskingCapability', routeAction: 'show');
Route::staNavigation('Tasks', 'TaskingCapability', TaskingCapabilityController::class, controllerMethod: 'forTask', routeAction: 'show');

// OGC 15-078r6 § 9.2.4 / § 9.3.2 — arbitrary-depth navigation chaining
// (`Observations(1)/Datastream/Thing/Locations`). This catch-all MUST be the
// last route registered: every specific entity, single-hop navigation and
// management route above wins the match first, so only genuinely deep (≥2
// segment) paths reach the ResourcePathController walker. The constraint
// requires the OGC `Set` / `Set(id)` grammar joined by at least one slash, so
// single-segment entity sets and dotted management paths never fall through.
Route::get('{resourcePath}', ResourcePathController::class)
    ->where('resourcePath', '[A-Za-z]+(\([0-9]+\))?(/[A-Za-z]+(\([0-9]+\))?)+')
    ->name('resourcePath');
