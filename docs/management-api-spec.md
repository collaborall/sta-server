# Management API Spec — STA Server

**Status:** Draft v1 — ready for implementation
**Targets:** sta-server post-v0.1
**Related:** [`docs/integration/ant-backend/INSTALL.md`](integration/ant-backend/INSTALL.md), [`docs/adr/0016-conformance-runner.md`](adr/0016-conformance-runner.md)

This document defines small additions to the STA server so an HTTP-based management UI (such as the STA Portal in the STA Portal) can register, monitor, and exercise multiple server instances without bespoke host-side glue per instance.

The OGC SensorThings REST surface (8 entity sets + nested navigation paths) is the **primary** integration point and already exists. This spec covers only the gaps around it.

---

## 0. Architecture context

### What the STA server already is

The STA server is a **Laravel 12 composer package** (`collaborall/testbed-sensordata-server`), not a standalone application. It plugs into a host (the worked example is `ant-backend`, but the package is host-agnostic) which provides:

- An authentication middleware (`auth_middleware`, default `auth:sanctum`)
- Two Gate abilities: `sta.read` and `sta.write`
- A `pgsql_sta` PostgreSQL connection with `timescaledb` + `postgis` extensions

The package contributes:

- 8 OGC entity sets at `/v1.1/{EntitySet}` with full CRUD + nested-navigation routes
- The OGC capabilities document at `GET /v1.1/`
- OData parsing (`$filter`, `$expand`, `$select`, `$orderby`, `$top`, `$skip`, `$count`)
- A `php artisan sta:conformance` CLI for running the OGC Conformance Test Suite locally
- TimescaleDB hypertable migrations for `observations`
- PostGIS-aware columns for `locations`

### What the STA server **is not**

- Not multi-tenant by itself. Tenant scoping is the host application's job (different `pgsql_sta` connection per tenant, or a tenant-aware Gate).
- Not addressable by a portal directly for management — the portal calls through ant-backend's `ExternalHttpRequestEvent` trigger, which calls the host (with the host's auth context), which then exposes the STA routes.
- Not aware of MQTT or batch insert — both are deferred (ADR-0011 plus the bulk-mode discussion in the connector's ADR-0004).

### Portal integration model

```
┌────────────────────────────────────────┐
│ STA Portal (Vue / ANT-app)             │
│ - registers servers in CAG_STA_SERVERS │
│ - calls server API via ANT trigger     │
└──────────────┬─────────────────────────┘
               │ ANT-trigger
               ▼
┌────────────────────────────────────────┐
│ ant-backend (Laravel host)             │
│ + collaborall/testbed-sensordata-server│
│   composer package                     │
│   routes/sta.php under /v1.1/*         │
└────────────────────────────────────────┘
```

The portal never speaks to the STA server directly. The "server" the portal registers is *the host application URL where the package is mounted*.

A single host can mount multiple package instances (e.g. one per tenant project) under different prefixes (`/{tenant}/v1.1/...`) — but the STA server itself only knows about one prefix per boot. Multi-tenant exposure is the host's composition concern.

### What the portal needs from the STA server

| Need | Status | How |
|---|---|---|
| Read 8 OGC entity sets | Done | Existing routes |
| Write 8 OGC entity sets (CRUD) | Done | Existing routes |
| Capabilities + conformance class IRIs | Done | `GET /v1.1/` |
| Self-describing health probe | **Gap** | New `GET /v1.1/health` (this spec, §1) |
| Quick stats (counts per entity set) | **Gap** | New `GET /v1.1/stats` (this spec, §2) |
| Trigger a conformance run via HTTP + retrieve results | **Gap** | New `POST /v1.1/conformance/runs` + `GET /v1.1/conformance/runs[/{id}]` (this spec, §3) |
| MQTT subscribe / publish | Out of scope here | Roadmap (separate spec) |
| Batch insert (`/v1.1/CreateObservations`) | Out of scope here | Roadmap (separate spec) |
| Audit log of changes | Out of scope here | Host's Spatie ActivityLog |

So the implementation work in this spec is **three small endpoints**. MQTT and batch insert are listed in §5 and §6 but are out of scope for the first iteration.

---

## 1. STA-1 — Health endpoint

**Goal:** the portal can verify "this STA server is reachable and able to serve requests" without having to hit a real entity collection.

### 1.1 Route

```
GET /v1.1/health
```

Not gated by `sta.read` (the portal needs to call this before any auth context is set up) — but does require `auth_middleware` to pass (host's normal auth). If the host wants the health endpoint to be reachable unauthenticated, it can mount the route outside the auth-group; the spec doesn't prescribe that.

### 1.2 Response

`200 OK` when healthy:

```json
{
  "status": "ok",
  "checked_at": "2026-05-21T10:00:00Z",
  "version": "0.2.0",
  "checks": {
    "database": "ok",
    "timescaledb_extension": "ok",
    "postgis_extension": "ok",
    "migrations": "ok"
  }
}
```

`503 Service Unavailable` when any check fails:

```json
{
  "status": "degraded",
  "checked_at": "2026-05-21T10:00:00Z",
  "version": "0.2.0",
  "checks": {
    "database": "ok",
    "timescaledb_extension": "missing",
    "postgis_extension": "ok",
    "migrations": "pending: 2026_05_19_000800_create_observations_hypertable"
  },
  "errors": [
    "Required Postgres extension 'timescaledb' is not installed."
  ]
}
```

### 1.3 Checks

- **database** — `SELECT 1` on `pgsql_sta` connection. Timeout 2s.
- **timescaledb_extension** — query `pg_extension` for `timescaledb` (already exists at boot per `extensions_required` config; this re-checks at request time).
- **postgis_extension** — same for `postgis`.
- **migrations** — compare `migrations` table state vs available migration files in the package; report any pending.

The boot-time `extensions_required` check fails the boot; this endpoint is a *runtime* re-check so a portal sees a degraded server rather than a connection-refused.

### 1.4 Acceptance criteria

- [ ] `GET /v1.1/health` returns 200 with all-ok payload on a fresh local install
- [ ] Dropping `timescaledb` extension → returns 503 with `timescaledb_extension: "missing"`
- [ ] Stale migration → returns 503 with the pending migration name
- [ ] DB connection unreachable → returns 503 within 2s, `database: "timeout"` or `database: "unreachable"`
- [ ] No write side-effects per call
- [ ] Response time on healthy state < 100ms typical, < 500ms p99

---

## 2. STA-2 — Stats endpoint

**Goal:** the portal can render dashboard-style counts ("12 Things, 30 Datastreams, 4.2M Observations") without paginating through entity collections.

### 2.1 Route

```
GET /v1.1/stats
```

Gated by `sta.read`.

### 2.2 Response

`200 OK`:

```json
{
  "computed_at": "2026-05-21T10:00:00Z",
  "counts": {
    "things": 12,
    "locations": 18,
    "historical_locations": 142,
    "sensors": 21,
    "observed_properties": 8,
    "datastreams": 30,
    "observations": 4218394,
    "features_of_interest": 6
  },
  "observations": {
    "earliest_phenomenon_time": "2026-04-12T00:00:00Z",
    "latest_phenomenon_time": "2026-05-21T09:59:32Z",
    "by_day_last_7": [
      { "day": "2026-05-15", "count": 14400 },
      { "day": "2026-05-16", "count": 14380 },
      { "day": "2026-05-17", "count": 14401 },
      { "day": "2026-05-18", "count": 14402 },
      { "day": "2026-05-19", "count": 14398 },
      { "day": "2026-05-20", "count": 14400 },
      { "day": "2026-05-21", "count": 9982 }
    ]
  }
}
```

### 2.3 Implementation notes

- The simple counts are `SELECT count(*)` per table. For `observations` this is expensive on a hypertable; use `SELECT count(*) FROM observations` with the planner-hint exception OR an `EXPLAIN`-derived approximation. **Acceptable trade-off:** if the table has >1M rows, return a `*_approximate` flag and use `pg_class.reltuples`. Document the threshold in the response when approximation is used.
- `earliest_phenomenon_time` / `latest_phenomenon_time` are O(1) via the hypertable's chunk min/max metadata.
- `by_day_last_7` is a time_bucket aggregation native to TimescaleDB.

### 2.4 Acceptance criteria

- [ ] All eight entity counts present in response
- [ ] Counts match `SELECT count(*)` on each underlying table (or `*_approximate` flag is present when applicable)
- [ ] Observations time-bounds correct against fixture data
- [ ] `by_day_last_7` returns exactly 7 days (most recent first OR oldest first — pick one and document)
- [ ] Response time < 1s on a database with 5M observations
- [ ] Gate `sta.read` denies a user without the ability

---

## 3. STA-3 — Conformance HTTP endpoint

**Goal:** the portal can trigger a CTS run and view results without SSH-ing to the server host.

### 3.1 Background

The existing `php artisan sta:conformance` command (ADR-0016) runs the OGC Conformance Test Suite scenarios in-process, produces an HTML report under `docs/conformance/YYYY-MM-DD-run.html`, and updates the matrix in `OGC-COMPLIANCE.md`. This is **CLI-only**.

This spec adds an HTTP wrapper that:
1. Triggers a run asynchronously (via Laravel queue, not blocking the request)
2. Returns a run-id that can be polled
3. Stores results in a small `conformance_runs` table on `pgsql_sta`
4. Serves results as JSON (and optionally the same HTML report)

### 3.2 Routes

| Method | Path | Purpose |
|---|---|---|
| `POST` | `/v1.1/conformance/runs` | Start an async conformance run |
| `GET`  | `/v1.1/conformance/runs` | List runs (most recent first), paginated |
| `GET`  | `/v1.1/conformance/runs/{id}` | One run with full results |
| `GET`  | `/v1.1/conformance/runs/{id}/report.html` | HTML report of a completed run |

Gated by `sta.write` for `POST`, `sta.read` for the others.

### 3.3 Request / response

#### `POST /v1.1/conformance/runs`

Request body (optional):

```json
{
  "scenarios": ["core", "filter", "expand"],
  "oracle_url": "https://oracle.example.org/v1.1"
}
```

- `scenarios` — optional filter, default = all registered scenarios. Names match the existing scenario lineup from ADR-0016 (core, resource-path, request-encoding, response-encoding, cud, filter, expand, orderby, select).
- `oracle_url` — optional. When present, the same scenarios run against this second STA implementation; diff is included in results.

Response `202 Accepted`:

```json
{
  "id": "01HNQ4MR2KZP3W4V5J6X9YQX2",
  "status": "queued",
  "queued_at": "2026-05-21T10:05:00Z",
  "scenarios": ["core", "filter", "expand"]
}
```

#### `GET /v1.1/conformance/runs/{id}`

Response `200 OK`:

```json
{
  "id": "01HNQ4MR2KZP3W4V5J6X9YQX2",
  "status": "completed",
  "queued_at": "2026-05-21T10:05:00Z",
  "started_at": "2026-05-21T10:05:01Z",
  "finished_at": "2026-05-21T10:05:32Z",
  "duration_ms": 31420,
  "overall": "pass",
  "summary": { "passed": 47, "failed": 0, "warnings": 2, "skipped": 0 },
  "scenarios": [
    {
      "id": "core",
      "name": "Core / Sensing",
      "status": "pass",
      "ogc_class": "http://www.opengis.net/spec/iot_sensing/1.1/req/datamodel",
      "assertions": [
        { "section": "OGC 15-078r6 §9.2.1", "name": "capabilities document advertises 8 entity sets", "status": "pass" },
        { "section": "OGC 15-078r6 §8.2.1", "name": "GET /v1.1/Things returns collection envelope", "status": "pass" }
      ]
    }
  ],
  "oracle_diff": null,
  "report_url": "/v1.1/conformance/runs/01HNQ4MR2KZP3W4V5J6X9YQX2/report.html"
}
```

Possible `status` values: `queued`, `running`, `completed`, `failed`. `overall` is one of `pass`, `warn`, `fail`.

#### `GET /v1.1/conformance/runs`

Standard pagination shape. Each item is the same as the detail response but with `scenarios` omitted (use the detail endpoint for full results):

```json
{
  "value": [
    { "id": "...", "status": "completed", "queued_at": "...", "overall": "pass", "summary": {...} }
  ],
  "@iot.nextLink": "/v1.1/conformance/runs?$top=10&$skip=10"
}
```

#### `GET /v1.1/conformance/runs/{id}/report.html`

Returns the existing ADR-0016 HTML report verbatim, with `Content-Type: text/html`. 404 if the run isn't completed yet.

### 3.4 Storage

New migration creates a small `conformance_runs` table on `pgsql_sta`:

```sql
CREATE TABLE conformance_runs (
  id UUID PRIMARY KEY,
  status TEXT NOT NULL,
  queued_at TIMESTAMPTZ NOT NULL,
  started_at TIMESTAMPTZ,
  finished_at TIMESTAMPTZ,
  overall TEXT,
  summary_json JSONB,
  scenarios_json JSONB,
  report_html TEXT,
  oracle_url TEXT,
  oracle_diff_json JSONB
);
CREATE INDEX ON conformance_runs (queued_at DESC);
```

Retention: drop rows older than `config('sensorthings.conformance.retention_days', 90)`. Background `php artisan sta:conformance:prune` command (scheduled daily via Laravel scheduler).

### 3.5 Execution

Use Laravel's queue system. New job `RunConformanceJob extends ShouldQueue`:
1. Marks the row `running`, sets `started_at`
2. Invokes the same scenario runner used by the artisan command
3. Stores serialized results in `scenarios_json`
4. Generates and stores the HTML report in `report_html`
5. Marks `completed`, sets `finished_at`

Host application must run a queue worker that processes this queue. Document in `docs/integration/ant-backend/INSTALL.md` step.

### 3.6 Acceptance criteria

- [ ] `POST /v1.1/conformance/runs` returns 202 + run-id; row visible in `conformance_runs` with `queued`
- [ ] Queue worker processes the job; row transitions to `running` then `completed`
- [ ] Same scenarios as the CLI run produce identical pass/fail outcomes
- [ ] `GET /v1.1/conformance/runs/{id}` returns the structured result
- [ ] `GET /v1.1/conformance/runs/{id}/report.html` returns the HTML report
- [ ] `oracle_url` parameter runs scenarios against the oracle URL and includes the diff
- [ ] Retention prune removes rows older than the configured threshold
- [ ] Gates enforce `sta.read` and `sta.write` appropriately

---

## 4. Multi-server portal model (clarification, no implementation work)

The portal stores one row per registered STA server in its own `CAG_STA_SERVERS` table (defined portal-side, not here):

```
CAG_STA_SERVERS
  id, name, base_url, auth_token_env_var, project_id, created_at, …
```

When the portal needs to call an STA server, it:
1. Looks up the registry row by `id`
2. Uses an ant-backend `ExternalHttpRequestEvent` trigger configured with `base_url` + the resolved token
3. Issues `GET /v1.1/...` to that host

**The STA server itself has no concept of "being registered" — it just answers HTTP requests.** This spec doesn't add anything for that flow; it's already supported by the existing OGC routes plus the three new endpoints in §1-3.

For multi-tenant scenarios where one host application mounts multiple STA packages under different prefixes, each prefix is a different registry row in the portal. The host application is responsible for prefix routing.

---

## 5. Out of scope — roadmap items

These exist because the testbed scope eventually wants them, but are **not part of this spec**:

- **MQTT extension** — subscriptions, publish on observation create. Tracked as STA-2 roadmap (separate ADR + spec needed).
- **Batch insert** — `POST /v1.1/CreateObservations` with `dataArray`. Wired in config (`bulk.max_payload_bytes`, `bulk.max_items`) but no implementation. The sta-connector has bulk-mode wired as a feature flag against this endpoint (ADR-0004 in connector).
- **Outbound webhooks** on observation create. Out of scope.
- **Server-side audit log of write operations**. The host application's Spatie ActivityLog covers this where used.

When these land, they get their own specs (and their own portal-side feature work). The three endpoints in this spec are the minimum to unblock portal phase 1.

---

## 6. Implementation order

Build in this sequence — each step ends with the test suite groen, Pint groen, PHPStan max groen, Rector groen (per repo CONTRIBUTING.md):

1. **STA-1 health endpoint** — controller + tests. No DB schema changes. ADR optional (small enough to fold into the existing capabilities ADR if desired).
2. **STA-2 stats endpoint** — controller + tests. Add the count-approximation logic + threshold. Document in a short ADR if the approximation behaviour gets non-trivial.
3. **STA-3 conformance HTTP** — migration for `conformance_runs`, controller + queued job + retention command. Reuses ADR-0016's scenario runner; ADR amendment notes the new HTTP layer.

Effort estimate, calibrated to existing project velocity:

- STA-1: 1 day code + 0.5 day tests + 0.5 day docs
- STA-2: 1 day code + 0.5 day tests + 0.5 day docs (more if approximation gets fancy)
- STA-3: 3 days code + 1.5 days tests + 1 day docs (most complex of the three)

**Total: ~8.5 dev-days** including ADR amendments and integration-doc updates in `docs/integration/ant-backend/`.

---

## 7. Open questions

1. **Health endpoint auth.** Should `GET /v1.1/health` bypass `auth_middleware` so the portal can probe before login? Current spec inherits `auth_middleware`. Decide before STA-1 starts.
2. **Stats endpoint scope per project/tenant.** The package is currently single-tenant per `pgsql_sta` connection. Counts are global per connection. If a host mounts multiple instances per tenant, stats are naturally tenant-scoped. Document the assumption — no code change needed.
3. **Conformance retention period.** Default 90 days seems generous; the demo only needs ~30. Make configurable, document the default.
4. **Conformance against a remote oracle URL.** Should the portal be able to set this from its UI, or is it operator-only? Decide whether `oracle_url` should be a parameter or come from server config only.
5. **HTML report security.** Reports are stored as raw HTML in the DB and served back as `text/html`. The report generator is internal so XSS risk is low, but `Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'` should be the response header. Verify the existing report generator's HTML is CSP-compatible.
6. **Queue worker requirement.** STA-3 needs a queue worker running on the host. Document this in `docs/integration/ant-backend/INSTALL.md` as a prerequisite. Currently the package has no queued jobs so this is a new ops requirement.

---

## 8. References

- [`docs/integration/ant-backend/INSTALL.md`](integration/ant-backend/INSTALL.md) — current host wiring
- [`docs/adr/0016-conformance-runner.md`](adr/0016-conformance-runner.md) — CLI conformance runner this spec extends
- [`docs/adr/0011-observation-hypertable.md`](adr/0011-observation-hypertable.md) — TimescaleDB hypertable for stats endpoint
- [`docs/openapi.yaml`](openapi.yaml) — existing OpenAPI doc that should be extended for these three endpoints

When the spec lands, regenerate `openapi.yaml` to include the three new endpoints.

---

## 9. STA-9 — Live server-config endpoint

**Goal:** the portal's Config-tab can read the effective server configuration
and edit the runtime-tunable subset without a deploy or a server restart.
Cross-reference: the portal integration contract §E-9.1 (GET) and §E-9.2
(POST), and the portal-side contract in `src/config/serverConfigSchemas.ts` +
`src/stores/serverConfig.ts`.

### 9.1 Routes

| Method | Path | Gate | Route name |
|--------|------|------|-----------|
| GET | `/v1.1/config` | `sta.read` | `sensorthings.config.show` |
| POST | `/v1.1/config` | `sta.write` | `sensorthings.config.update` |

Both routes stay **inside** the host `StaGate` (neither is on `BYPASS_ROUTES`),
matching the `/stats` and conformance decisions. Responses carry the OGC
`Content-Type: application/json;charset=UTF-8` header and the
`JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE` encoding; failures use the OGC
error envelope (`STA-400` for validation / immutable-key rejection).

### 9.2 GET response shape

A snake_case mirror of `config/sensorthings.php` — file defaults overlaid with
any persisted runtime overrides:

```json
{
  "route_prefix": "v1.1",
  "connection": { "name": "pgsql_sta", "driver": "pgsql" },
  "auth_middleware": "auth:sanctum",
  "middleware": [],
  "gates": { "read": "sta.read", "write": "sta.write" },
  "pagination": { "default_top": 100, "max_top": 10000 },
  "odata": { "expand_max_depth": 2, "expand_default_top": 100 },
  "bulk": { "max_payload_bytes": 1048576, "max_items": 1000 },
  "links": { "base_url": "https://sta.example.org/v1.1" },
  "extensions_required": ["timescaledb", "postgis"],
  "conformance": {
    "server_url": "http://localhost:8000/v1.1/",
    "oracle_url": null,
    "enabled_scenarios": [],
    "schedule": null
  },
  "tenancy": { "schema_per_license": false, "default_schema": "public" },
  "retention": { "observations_days": null }
}
```

`connection.driver` is resolved from `database.connections.{name}.driver` (the
file config stores only the connection name). `conformance.enabled_scenarios` /
`conformance.schedule`, `tenancy.*` and `retention.observations_days` have no
file-config key yet; they default to `[] / null / false / "public" / null` and
become non-null once an override is persisted (scenarios/schedule) or a future
ADR adds the file key (tenancy/retention).

### 9.3 POST — sparse patch, clamp-not-reject

The body is a sparse object with the same shape. Only four blocks are
runtime-editable:

| Block | Editable leaves | Clamp bounds |
|-------|-----------------|--------------|
| `pagination` | `default_top` | 1 .. 1000 |
| `pagination` | `max_top` | 1 .. 100000 |
| `odata` | `expand_max_depth` | 1 .. 5 |
| `odata` | `expand_default_top` | 1 .. 1000 |
| `bulk` | `max_payload_bytes` | 1024 .. 33554432 |
| `bulk` | `max_items` | 1 .. 10000 |
| `conformance` | `enabled_scenarios` | list of non-empty strings (trimmed, de-duped) |
| `conformance` | `schedule` | 5-field cron string, or `null`/`""` to clear |

Out-of-range **integers are clamped** into the bound, not rejected. A malformed
cron `schedule` is a syntax error, not a range error, so it is rejected with
`STA-400`. Unknown top-level keys and immutable / deploy-time keys
(`route_prefix`, `connection`, `auth_middleware`, `middleware`, `gates`,
`extensions_required`, `conformance.server_url`, `conformance.oracle_url`,
`tenancy`) are rejected with `STA-400`. The POST echoes back the freshly-applied
effective snapshot (same shape as GET) so the portal honours any clamping
without a second round-trip.

### 9.4 Persistence

Overrides live in a single-row-per-leaf key/value table
`server_config_overrides` on `pgsql_sta` (`key` TEXT PK = dotted config path,
`value` JSONB). `ServerConfigService::effective()` layers every row over the
file defaults on read, so a POST is reflected by the very next GET without a
restart. A sparse PATCH upserts only the leaves it touches, so two single-leaf
writes never clobber each other. The store is bound behind
`ServerConfigOverrideStore` so the service's validation/clamping logic is
unit-testable with an in-memory double.

### 9.5 Acceptance criteria

- [ ] `GET /v1.1/config` returns every key the portal `serverConfig` normaliser reads
- [ ] `POST /v1.1/config` clamps an out-of-range integer into its bound
- [ ] A persisted POST is reflected by a subsequent GET (no restart)
- [ ] `POST` rejects an immutable / deploy-time key with `STA-400`
- [ ] Gate `sta.read` denies GET, `sta.write` denies POST when absent

When this section changes, regenerate `openapi.yaml` (the `ServerConfig` /
`ServerConfigUpdate` schemas are hand-maintained and survive regeneration).

---

## 11. STA-11 — Connector admin-API proxy

**Goal:** the STA Portal can read an on-prem STA Connector's `/admin/*`
management API (health, queue, sources, runs, …) **through this server**, so the
connector's admin token stays server-side and the browser never holds it. The
connector lives on a private network and authenticates its `/admin/*` surface
with a bearer token (`CONNECTOR_ADMIN_TOKEN`); the portal cannot — and must not
— hold that token. This proxy is the server-side hop the connector's own spec
(`sta-connector/docs/management-api-spec.md` §1.5) assumes ("The portal calls
through a server-side proxy").

This was deliberately **not** routed through ant-backend: ANT Core stays generic
and the connector secret lives with the STA server that owns the connector
relationship.

### 11.1 Configuration

Connectors are declared in `config/sensorthings.php` under `connectors`, keyed by
`connector_id` (which equals the connector Thing's `name` — the same id the portal
puts in the URL). Each block resolves from env:

```php
'connectors' => [
    'sta-connector1' => [
        'base_url' => env('STA_CONNECTOR1_BASE_URL'),       // e.g. https://connector1.internal:8443
        'admin_token' => env('STA_CONNECTOR1_ADMIN_TOKEN'), // server-side only; never returned
        'default_timeout' => (int) env('STA_CONNECTOR1_TIMEOUT', 10),
    ],
],
```

Add one block per connector (`STA_CONNECTOR2_*`, …). The **server host must be able
to reach `base_url`** (private network / VPN / mesh). The `admin_token` is read
server-side only and is injected as `Authorization: Bearer <token>` on the
outbound call — it never appears in any response body.

### 11.2 Routes

All routes are **reads**, gated `sta.read` (inside the host `StaGate`; none is on
`BYPASS_ROUTES`). `{connectorId}` and `{name}` may contain hyphens. Route names are
`sensorthings.connectors.*`.

| Method & path (this server)                              | Forwards to (connector)            | Bearer |
|----------------------------------------------------------|------------------------------------|--------|
| `GET /v1.1/connectors/{connectorId}/info`                | `GET /admin/connector/info`        | no     |
| `GET /v1.1/connectors/{connectorId}/health`              | `GET /admin/health`                | yes    |
| `GET /v1.1/connectors/{connectorId}/queue`               | `GET /admin/queue`                 | yes    |
| `GET /v1.1/connectors/{connectorId}/quarantine`          | `GET /admin/quarantine`            | yes    |
| `GET /v1.1/connectors/{connectorId}/runs/stats`          | `GET /admin/runs/stats`            | yes    |
| `GET /v1.1/connectors/{connectorId}/sources`             | `GET /admin/sources`               | yes    |
| `GET /v1.1/connectors/{connectorId}/sources/{name}`      | `GET /admin/sources/{name}`        | yes    |
| `GET /v1.1/connectors/{connectorId}/sources/{name}/logs` | `GET /admin/sources/{name}/logs`   | yes    |
| `GET /v1.1/connectors/{connectorId}/runs`                | `GET /admin/runs`                  | yes    |
| `GET /v1.1/connectors/{connectorId}/sources/{name}/runs` | `GET /admin/sources/{name}/runs`   | yes    |
| `GET /v1.1/connectors/{connectorId}/runs/{id}`           | `GET /admin/runs/{id}`             | yes    |

The `/info` route forwards **without** a bearer because the connector serves it
ungated (it returns no secrets). Route ordering is load-bearing: `/runs/stats`
precedes `/runs/{id}`, and `/sources/{name}/logs` + `/sources/{name}/runs`
precede the bare `/sources/{name}`.

### 11.3 Forwarding behaviour

- **Query passthrough.** The inbound query string is forwarded transparently
  (e.g. `?since=…&status=error&limit=50` on `/runs`).
- **Timeout + retry.** The configured `default_timeout` (seconds) bounds the
  upstream call. On an upstream **408** the proxy retries **once** (the connector
  returns 408 for a cycle that didn't finish in time; a transient stall on a read
  deserves one more attempt).
- **Verbatim relay.** The connector's JSON body is returned **unchanged** with its
  status. A connector non-2xx (e.g. `404 source_not_found`, `401` bad token) is
  passed through with its upstream status + its own error envelope, so the portal
  sees connector-level errors directly.

### 11.4 Response shapes

On success the body is the connector's `/admin/*` payload verbatim. Example for
`GET /v1.1/connectors/sta-connector1/health` (see the connector spec §1.2 for the
full shape):

```json
{
  "status": "ok",
  "sources": [
    { "name": "site-a-temp", "state": "running", "queue_depth": 0, "last_error": null }
  ],
  "upstream": { "reachable": true, "last_failure_reason": null }
}
```

`GET /v1.1/connectors/sta-connector1/runs`:

```json
{
  "runs": [
    {
      "id": 18241,
      "source_name": "modbus-pomp-a",
      "event": "batch_publish",
      "status": "success",
      "started_at": "2026-05-21T08:35:00Z",
      "items_in": 5,
      "items_out": 5
    }
  ],
  "next_cursor": "eyJpZCI6MTgyNDF9"
}
```

### 11.5 Error shapes (how the portal distinguishes failure modes)

Proxy-level failures use the package OGC error envelope. The portal branches on
`error.code` and `error.target`:

| Condition                                  | HTTP | `error.code`         | `error.target`     |
|--------------------------------------------|------|----------------------|--------------------|
| Unknown / unconfigured connector id        | 404  | `STA-404`            | `connectors/{id}`  |
| Connector registered but no `admin_token`  | 502  | `STA-502-CONNECTOR`  | `config`           |
| Connector unreachable (DNS/connect/TLS/RT) | 502  | `STA-502-CONNECTOR`  | `transport`        |
| Connector answered (any status)            | —    | (connector's body relayed verbatim with its upstream status) |
| Caller lacks `sta.read`                     | 403  | `STA-403`            | `sta.read`         |

So: a `STA-502-CONNECTOR` with `target=transport` is a **transport failure**
(no connector response at all); any non-2xx **with the connector's own body** is a
**connector-level** error the portal can read directly from the upstream status.

```json
{ "error": { "code": "STA-502-CONNECTOR", "message": "Connector 'sta-connector1' is unreachable.", "target": "transport" } }
```

### 11.6 Security

- The admin token is **server-side only** (config/env). It is injected on the
  outbound request and **never** appears in any response body — there is a
  regression test asserting this across the happy path and every proxy error path.
- All routes are gated `sta.read`; an unauthenticated/under-privileged portal gets
  a `STA-403` envelope, never connector data.

### 11.7 Acceptance criteria

- [ ] Gated route forwards with `Authorization: Bearer <admin_token>` to the
      correct `/admin/*` path
- [ ] `/info` forwards **without** a bearer
- [ ] Inbound query string is forwarded transparently
- [ ] `/runs/stats` vs `/runs/{id}` and `/sources/{name}/logs` vs `/sources/{name}`
      resolve to the right upstream paths
- [ ] A single retry occurs on an upstream 408
- [ ] Connector body + status are relayed verbatim (incl. non-2xx)
- [ ] Unknown connector → `STA-404`; missing token → `STA-502-CONNECTOR`
      (`target=config`); unreachable → `STA-502-CONNECTOR` (`target=transport`)
- [ ] The admin token never appears in any response body (regression)
- [ ] `sta.read` denies a caller without the ability

When this section changes, regenerate `openapi.yaml` (the `ConnectorAdminResponse`
support schema is hand-maintained and survives regeneration).

### 11.8 Deployment note

The STA server process must be able to reach each connector's `base_url`. The
connector binds its admin surface to loopback or a private interface (never the
public internet — see the connector spec §1.5), so the STA server is expected to
sit on the same private network / VPN / mesh as the connector. Set
`STA_CONNECTOR1_BASE_URL` + `STA_CONNECTOR1_ADMIN_TOKEN` in the STA server's
environment; rotate the token by updating the env var (the connector hot-rotates
via SIGHUP, see connector ADR-0008).
