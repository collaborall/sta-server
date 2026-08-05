<?php

declare(strict_types=1);

/**
 * Default configuration for the OGC SensorThings API package.
 *
 * Every key here is overridable by the host application via a published copy
 * at config/sensorthings.php. The package reads only via config('sensorthings.*');
 * no env() calls inside src/ — keeps the package testable and host-agnostic
 * (RULES.md R2).
 */
return [
    /*
    |--------------------------------------------------------------------------
    | Route prefix
    |--------------------------------------------------------------------------
    |
    | OGC 15-078r6 mandates a versioned prefix. Default matches the spec.
    | The host module may wrap routes under an additional prefix, but the
    | tail must stay /v1.1.
    */
    'route_prefix' => 'v1.1',

    /*
    |--------------------------------------------------------------------------
    | Database connection
    |--------------------------------------------------------------------------
    |
    | RULES.md R3.1 — every STA migration and query targets this connection.
    | The host application defines the connection itself in config/database.php.
    */
    'connection' => 'pgsql_sta',

    /*
    |--------------------------------------------------------------------------
    | Authentication middleware
    |--------------------------------------------------------------------------
    |
    | The package never references a guard directly. The host app injects its
    | own guard string here (e.g. 'auth:sanctum', 'auth:keycloak').
    */
    'auth_middleware' => 'auth:sanctum',

    /*
    |--------------------------------------------------------------------------
    | Host-supplied route middleware
    |--------------------------------------------------------------------------
    |
    | The package owns the `/v1.1` prefix and registers its route file exactly
    | once inside `SensorThingsServiceProvider::registerRoutes()` (RULES.md R5).
    | The host application contributes additional middleware (auth guard, gate
    | enforcement, rate limiters, …) by populating this list — the package
    | merges it into its own route group before the routes are evaluated.
    |
    | Keeping middleware composition declarative (config) instead of imperative
    | (a second `Route::group([...])` on the host side wrapping the package's
    | route file) is what prevents the route file from being evaluated twice
    | and dumping duplicate routes at the host application root.
    */
    'middleware' => [],

    /*
    |--------------------------------------------------------------------------
    | Authorization gates
    |--------------------------------------------------------------------------
    |
    | The host app registers Gate definitions for these ability names and
    | maps its own permission model onto them.
    */
    'gates' => [
        'read' => 'sta.read',
        'write' => 'sta.write',
    ],

    /*
    |--------------------------------------------------------------------------
    | Pagination
    |--------------------------------------------------------------------------
    |
    | OGC permits server-defined defaults and maxima. We default to 100 and
    | cap at 10_000 — testbed traffic is modest and 10k is the contractual
    | maximum we advertise.
    */
    'pagination' => [
        'default_top' => 100,
        'max_top' => 10_000,
    ],

    /*
    |--------------------------------------------------------------------------
    | OData query options
    |--------------------------------------------------------------------------
    |
    | STA-010b — `$expand` depth limit is defence-in-depth against deeply-
    | nested expansion requests that would otherwise compose into expensive
    | joins against the Observation hypertable. Default is 2 per OGC
    | § 9.4.3's typical client workload (`Thing($expand=Datastreams($expand=
    | Observations))`); the testbed can raise this in `config/sensorthings.php`
    | on the host app if a deeper trace is required.
    |
    | `expand_default_top` bounds the per-expand collection size when the
    | client omits an inner `$top`. Mirrors `pagination.default_top` so the
    | inner-collection cost stays comparable to a top-level list call.
    */
    'odata' => [
        'expand_max_depth' => 2,
        'expand_default_top' => 100,
    ],

    /*
    |--------------------------------------------------------------------------
    | Bulk write limits
    |--------------------------------------------------------------------------
    |
    | RULES.md R6.4 — write endpoints accept up to these limits and return
    | HTTP 413 above them.
    */
    'bulk' => [
        'max_payload_bytes' => 1_048_576,
        'max_items' => 1000,
    ],

    /*
    |--------------------------------------------------------------------------
    | Link generation
    |--------------------------------------------------------------------------
    |
    | base_url is the absolute URL prefix used to build @iot.selfLink and
    | @iot.navigationLink values. If left null, the package falls back to
    | URL::to() using the inbound request — fine for dev, but production
    | deployments behind reverse proxies should set this explicitly.
    */
    'links' => [
        'base_url' => env('STA_BASE_URL'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Conformance runner (STA-013)
    |--------------------------------------------------------------------------
    |
    | Defaults consumed by `sta:conformance` when its CLI flags are absent.
    | The runner does not boot the server itself; `server_url` points at a
    | running instance (local `php artisan serve`, Sail, or a deployed
    | environment). `oracle_url` is optional — when set and reachable, the
    | scenarios record a side-by-side comparison in the HTML report.
    */
    'conformance' => [
        'server_url' => 'http://localhost:8000/v1.1/',
        'oracle_url' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Required Postgres extensions
    |--------------------------------------------------------------------------
    |
    | RULES.md R3.2 — the ExtensionGuard refuses to register routes if any
    | of these are missing on the configured connection.
    */
    'extensions_required' => ['timescaledb', 'postgis'],

    /*
    |--------------------------------------------------------------------------
    | MQTT publisher (RQ3 SPEC §2)
    |--------------------------------------------------------------------------
    |
    | The Tasking-extension publishes a JSON envelope on
    | `{topic_prefix}/Tasks/{taskingCapabilityId}` whenever a Task transitions
    | into status='pending'. When `host` is null (broker not configured) the
    | publisher logs a warning and returns — POST /Tasks still succeeds and
    | connectors fall back to polling `GET /Tasks?$filter=status eq 'pending'`.
    */
    /*
    |--------------------------------------------------------------------------
    | CORS (portal direct access)
    |--------------------------------------------------------------------------
    |
    | When the portal talks to STA directly (no ANT-trigger proxy in between)
    | browser preflight + credentialed requests require CORS. `allowed_origins`
    | is a comma-separated list of exact origins; leaving it empty disables
    | CORS entirely (server-to-server default). `*` is honoured only when
    | `allow_credentials=false` (browsers reject the combination per Fetch
    | spec, so the middleware also refuses to emit it).
    */
    'cors' => [
        'allowed_origins' => env('STA_CORS_ALLOWED_ORIGINS', ''),
        'allow_credentials' => filter_var(env('STA_CORS_ALLOW_CREDENTIALS', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cookie-as-Bearer auth bridge
    |--------------------------------------------------------------------------
    |
    | Browser portals that authenticate via an HttpOnly session cookie cannot
    | attach a Bearer token themselves. When enabled, the CookieBearerAuth
    | middleware copies the configured cookie value into the Authorization
    | header before the host auth guard runs. Disable to fall back to pure
    | header-based bearer auth.
    */
    'auth' => [
        'cookie_name' => env('STA_AUTH_COOKIE_NAME', 'access_token'),
        'cookie_bearer_enabled' => filter_var(env('STA_AUTH_COOKIE_BEARER', true), FILTER_VALIDATE_BOOLEAN),
        // Toggle the Sanctum integration (token model rebind + auth:sanctum
        // wiring on /v1.1/auth/* routes). Disable for hosts that ship their
        // own auth stack and want to keep Sanctum dormant.
        'sanctum_enabled' => filter_var(env('STA_AUTH_SANCTUM', true), FILTER_VALIDATE_BOOLEAN),
        // Whitelist for `POST /v1.1/auth/tokens` — unknown abilities yield
        // 422. Mirrors the gate ability strings used by the integration's
        // StaGate middleware.
        'allowed_abilities' => ['sta.read', 'sta.write', 'secrets.read', 'secrets.write', 'tasks.write', 'tokens.write'],
        // Abilities granted to the short-lived token returned by
        // `POST /v1.1/auth/login`. The portal trades this token in for a
        // long-lived scoped token via `POST /v1.1/auth/tokens`.
        'default_abilities' => ['sta.read', 'sta.write'],
    ],

    'mqtt' => [
        'publish' => [
            'host' => env('STA_MQTT_HOST'),
            'port' => (int) env('STA_MQTT_PORT', 1883),
            'tls' => (bool) env('STA_MQTT_TLS', false),
            'username' => env('STA_MQTT_USER'),
            'password' => env('STA_MQTT_PASS'),
            'topic_prefix' => env('STA_MQTT_TOPIC_PREFIX', 'v1.1'),
            'client_id_prefix' => env('STA_MQTT_CLIENT_ID_PREFIX', 'sta-server'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | On-prem STA Connectors (server-side admin-API proxy)
    |--------------------------------------------------------------------------
    |
    | The STA Portal reads an on-prem connector's `/admin/*` management API
    | THROUGH this server (ConnectorProxyController) so the connector's admin
    | token never reaches the browser. Each entry is keyed by `connector_id`,
    | which MUST equal the connector Thing's `name` — the same id the portal
    | puts in the proxy URL (`/v1.1/connectors/{connectorId}/...`).
    |
    | Per-connector block:
    |   - base_url        absolute URL of the connector's admin surface root,
    |                     e.g. `https://connector1.internal:8443`. The proxy
    |                     appends the `/admin/*` path; trailing slashes are
    |                     trimmed. `null` (env unset) means the connector is
    |                     not configured and the proxy returns STA-404.
    |   - admin_token     the connector's `CONNECTOR_ADMIN_TOKEN`. Read
    |                     server-side ONLY and injected as `Authorization:
    |                     Bearer <token>` — it MUST never appear in any
    |                     response body. `null` (env unset) means the proxy
    |                     cannot authenticate the gated routes and returns
    |                     STA-502-CONNECTOR (the ungated `/info` route still
    |                     works without a token).
    |   - default_timeout per-request timeout in seconds for the upstream call.
    |
    | Add one block per connector. `sta-connector1` ships as the worked
    | example; copy it and bump the env-var suffix (STA_CONNECTOR2_*, …) for
    | further connectors. The server host must be able to reach `base_url`.
    */
    'connectors' => [
        'sta-connector1' => [
            'base_url' => env('STA_CONNECTOR1_BASE_URL'),
            'admin_token' => env('STA_CONNECTOR1_ADMIN_TOKEN'),
            'default_timeout' => (int) env('STA_CONNECTOR1_TIMEOUT', 10),
        ],
    ],
];
