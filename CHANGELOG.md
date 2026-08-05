# Changelog

All notable changes to `collaborall/testbed-sensordata-server` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Released under the Apache License, Version 2.0 (2026).

## [Unreleased]

### Fixed — nested Observation create no longer returns 405 (STA v1.1 non-conformance)

- `POST /v1.1/Datastreams({id})/Observations` now **creates** an Observation
  linked to the Datastream identified in the URL, returning `201` with a
  `Location` header — it previously returned `STA-405` because only a GET route
  was registered for the path. OGC 15-078r6 § 9.2.6 requires POSTing to a
  navigation-link collection to create the related entity with the parent link
  set. Reported on the Geonovum testbed bug thread (discussion #10); FROST
  supports this and it is the dominant ingestion path. The parent comes from
  the URL: a body `Datastream` link is optional, and one that conflicts with
  the URL id is rejected with `STA-400`. The FeatureOfInterest is auto-resolved
  per § 10.2.1 exactly as on `POST /v1.1/Observations`.

### Fixed — `$filter` now supports the string-predicate functions (STA v1.1 non-conformance)

- `substringof`, `startswith`, `endswith` and `contains` are now recognised in
  `$filter` (OGC 15-078r6 § 9.3.3.5.1). `GET /v1.1/Things?$filter=substringof('netatmo', name)`
  previously returned `STA-400` ("expected comparison operator, got '('")
  because the grammar only recognised the geospatial functions. Reported on the
  Geonovum testbed bug thread (discussion #10).
- Both operands are general string expressions — each may be a property
  reference **or** a string constant, per the FROST maintainer's clarification
  on the thread. `substringof('a', 'b')` evaluates to a boolean (empty result,
  not an error) and `substringof(name, description)` compares column-to-column.
  Functions map to `strpos` / `starts_with` / `right`, which treat operands as
  literal text (case-sensitive, no LIKE-wildcard interpretation). Note the
  OData argument order: `substringof(needle, haystack)` but
  `startswith`/`endswith`/`contains(haystack, needle)`.

### Fixed — `$filter` accepts an ISO 8601 interval literal on phenomenonTime

- `GET /v1.1/Observations?$filter=phenomenonTime eq <start>/<end>` no longer
  returns `STA-400` ("unexpected token '/'"). The lexer now recognises the OGC
  15-078r6 § 8.2.7 TimeInterval literal (`<start>/<end>`). Because an interval's
  start instant is what we persist (ADR-0011), the filter matches on that start.
  Reported on the Geonovum testbed bug thread (discussion #10). Full
  interval-valued storage/matching remains a tracked follow-up; the conformant
  `phenomenonTime ge <start> and phenomenonTime le <end>` range idiom is
  unaffected.

### Fixed — value lists are no longer enforced as closed enums (STA v1.1 non-conformance)

- `Sensor`, `Location` and `FeatureOfInterest` `encodingType` now accept any
  non-empty media type. The media-type lists in OGC 15-078r6 § 8.2.2 / § 8.2.5
  / § 8.2.8 are **non-exclusive examples**, not a closed set — the FROST
  maintainer confirmed this on the Geonovum testbed bug thread (discussion
  #10: *"the lists in the spec are not exclusive: Other encodingTypes are
  permitted"*). In particular `application/vnd.geo+json` (used by the
  connector) is now accepted where it previously returned `STA-422`.
- `Datastream` `observationType` now accepts any non-empty string. The OGC OM
  value list in § 8.2.4 is non-exclusive and the field is removed in STA 2.0;
  FROST does not enforce it, so neither do we.
- `ObservedProperty` `definition` now accepts any absolute URI, not only
  `http`/`https` URLs. § 8.2.6 defines it as a URI, so URN-style vocabulary
  identifiers (e.g. `urn:ogc:def:…`) are now valid; scheme-less strings are
  still rejected.
- The well-known values remain documented in the OpenAPI spec as `examples`
  (previously closed `enum`s), and `ObservationTypes` still exposes the OM
  constants for factories/tests. Removed the now-unused `SensorEncodings` and
  `LocationEncodings` registries.

### Fixed — `unitOfMeasurement` now accepts null values (OGC 18-088 Table 10)

- Creating or replacing a Datastream with `null` values in
  `unitOfMeasurement` (`name` / `symbol` / `definition`) no longer returns
  `STA-422`. OGC 18-088 Table 10 states these properties **SHALL** be null
  when a Datastream has no unit (e.g. an `OM_TruthObservation` — boolean /
  PIR streams), so the previous `required|string` rules were a v1.1
  non-conformance. Reported on the Geonovum testbed bug thread.
- The `unitOfMeasurement` object stays mandatory, but its three keys are now
  validated as nullable strings and may be omitted; the server backfills any
  missing key with `null` so responses always carry the canonical three-key
  shape (matching the FROST reference server). Empty `{}` is accepted; a
  fully-absent `unitOfMeasurement` still returns `STA-422`.

### Fixed — nested `$select` inside `$expand` + `@iot.id` in `$select`

- `$select` inside an `$expand` item now **projects** the expanded child
  instead of returning `STA-400 "not yet implemented (STA-010c)"`. A
  request such as
  `GET /v1.1/Datastreams?$expand=Sensor($select=@iot.id,name)` now returns
  each expanded `Sensor` restricted to `@iot.id`, `@iot.selfLink` and
  `name`, per OGC 15-078r6 § 9.4.3 + § 9.4.4. Projection recurses to
  arbitrary depth and folds a sibling nested `$expand` into the kept set
  (§ 9.4.4 "$expand implies select"). Reported on the Geonovum testbed
  bug thread.
- The OGC control-information annotations `@iot.id` and `@iot.selfLink`
  are now accepted in `$select` (top-level and nested). Previously the
  lexer rejected the leading `@` with
  `STA-400 "unexpected character '.'"`, so any client using the
  FROST-style `$select=@iot.id,…` failed. A new `TokenType::Annotation`
  is lexed and `SelectProjector` treats the two annotations as
  always-valid select targets.
- `$orderby` inside `$expand` remains deferred (STA-010c follow-up) and
  still returns `STA-400`.

### Added — STA-9 live server-config endpoint (`GET|POST /v1.1/config`)

- Two new management routes implement §9 of
  `docs/management-api-spec.md` (portal TODOS §E-9.1 / §E-9.2) so the
  STA Portal's Config-tab shows and edits live server config instead of
  falling back to its baked-in defaults:
  - `GET /v1.1/config` → 200, gated `sta.read`. Returns a snake_case
    mirror of `config/sensorthings.php` (file defaults overlaid with any
    persisted runtime overrides). `connection.driver` is resolved from
    `database.connections.{name}.driver`.
  - `POST /v1.1/config` → 200 / 400, gated `sta.write`. Accepts a sparse
    patch of the runtime-editable subset (`pagination`, `odata`, `bulk`,
    `conformance.enabled_scenarios`, `conformance.schedule`). Out-of-range
    integers are **clamped** into their documented bounds rather than
    rejected; a malformed cron `schedule` and any unknown / immutable
    deploy-time key (`route_prefix`, `connection`, `auth_middleware`,
    `middleware`, `gates`, `extensions_required`,
    `conformance.server_url`, `conformance.frost_url`, `tenancy`) are
    rejected with the `STA-400` OGC envelope. The POST echoes the
    freshly-applied snapshot so the portal honours clamping without a
    second round-trip.
- New `server_config_overrides` table on `pgsql_sta` (migration
  `2026_05_28_002000_create_server_config_overrides_table`). A flat
  key/value store — `key` TEXT PK is a dotted config path
  (`pagination.max_top`), `value` is JSONB — so a sparse PATCH upserts
  only the leaves it touches and applies without a server restart.
- New `ServerConfigOverride` Eloquent entity, `ServerConfigService`
  (effective-config reader + validating/clamping override writer), and a
  `ServerConfigOverrideStore` interface with an Eloquent-backed default
  (`EloquentServerConfigOverrideStore`). The store is bound behind the
  interface so the service's validation/clamping/shape logic is
  unit-tested with an in-memory double, no DB required.
- `RouteIntrospector` registers the two routes as management operations;
  hand-maintained `ServerConfig` / `ServerConfigUpdate` schemas added to
  `docs/openapi.yaml` and the spec regenerated.
- Tests: `tests/Unit/Services/ServerConfigServiceTest.php` (shape,
  clamping, immutable-key rejection, cron validation, persistence
  round-trip) and `tests/Feature/ServerConfig/ServerConfigTest.php`
  (GET shape, POST clamping, persistence reflected on a subsequent GET,
  immutable-key 400, `sta.read`/`sta.write` gating, bypass-list check).

### Added — STA-043 HTTP wrapper around `sta:conformance` CLI

- Four new management routes implement §3 of
  `docs/management-api-spec.md`:
  - `POST /v1.1/conformance/runs` → 202 + UUID, gated `sta.write`.
    Enqueues a `RunConformanceJob` on the `sta-conformance` queue
    against an optional scenario filter + optional FROST oracle URL.
  - `GET /v1.1/conformance/runs` → 200, gated `sta.read`. Paginated
    list (newest-first, `$top` 1..100 default 20, `$skip` ≥0) with
    `@iot.nextLink` when more pages exist.
  - `GET /v1.1/conformance/runs/{id}` → 200 / 404, gated `sta.read`.
    Full run detail including the per-scenario assertions and the
    resolved `report_url` when the report file is on disk.
  - `GET /v1.1/conformance/runs/{id}/report.html` → 200 (text/html) /
    404, gated `sta.read`. Serves the verbatim ADR-0016 HTML report.
- New `conformance_runs` table on `pgsql_sta` (migration
  `2026_05_21_000900_create_conformance_runs_table`). UUID primary
  key, JSONB columns for summary / scenarios / frost_diff, a partial
  index on non-terminal `status` for cheap in-flight probes, and
  descending indexes on `queued_at` and `finished_at` for the list
  endpoint and the retention sweep respectively.
- New `ConformanceRun` Eloquent entity on `pgsql_sta` with explicit
  `$fillable`, datetime casts on the three timestamps, array casts on
  the three JSONB columns, and a `creating` hook that assigns the
  UUID before INSERT.
- New `RunConformanceJob` (`implements ShouldQueue`) drives the run
  through `queued → running → completed/failed`. Reuses the ADR-0016
  `ConformanceRunner::defaults()` factory — no refactor required, the
  runner was already programmatically callable. The job writes the
  per-run HTML report to `docs/conformance/<date>-http-<uuid>.html`
  so concurrent runs do not collide on the CLI's daily filename. No
  retries; failed runs are recorded and the operator decides whether
  to re-trigger.
- New `sta:conformance:prune` artisan command (default 30 days,
  overridable via `--days=`) deletes terminal-state rows older than
  the threshold. Wired into the host's Laravel scheduler via
  `Schedule::command(...)->daily()->withoutOverlapping()` so the
  sweep fires automatically when the host runs `schedule:work`.
  In-flight runs (`queued` / `running`) are never pruned.
- `RouteIntrospector` gains a `MANAGEMENT_OPERATIONS` map that
  declares per-status response refs for management endpoints whose
  shape does not fit the simple 200 + optional 503 pattern.
  Conformance is **deliberately not** added to
  `MANAGEMENT_DEGRADED_ROUTES` — none of its four routes has a
  degraded shape; failures bubble through the OGC error envelope
  as 400 / 403 / 404 / 500 (ADR-0018).
- Path-parameter introspection branches on the URI prefix so
  `/conformance/runs/{id}` declares its `{id}` as a UUID string,
  while the OGC entity routes keep their integer `{id}` shape.
- `docs/openapi.yaml` extended with the four new paths and six new
  schemas (`ConformanceRunRequest`, `ConformanceRunSummary`,
  `ConformanceRunQueued`, `ConformanceRunListItem`,
  `ConformanceRunList`, `ConformanceRunDetail`).
- `docs/integration/ant-backend/INSTALL.md` gains a new step 10
  "Start a queue worker" documenting the new operational requirement
  (`php artisan queue:work --queue=default,sta-conformance`).
- README's "Management endpoints" section gains four new rows.
- ADR-0018 documents the queued-not-sync rationale, the dedicated-
  table + UUID-id + verbatim-HTML decisions, the
  `MANAGEMENT_DEGRADED_ROUTES` exclusion design call, the 30-day
  retention default, and confirmation that the ADR-0016 runner did
  not need a refactor.

### Added — STA-042 `GET /v1.1/stats` management endpoint

- New `StatsController` exposes `GET /v1.1/stats`. Returns 200 with
  `{computed_at, counts, observations_approximate, observations}`
  where `counts` carries all eight entity-set row counts and
  `observations` carries `earliest_phenomenon_time`,
  `latest_phenomenon_time` and a seven-day `by_day_last_7`
  histogram. Implements §2 of `docs/management-api-spec.md`.
- Eight entity counts via `SELECT count(*)`. The observations count
  switches to `pg_class.reltuples::bigint` above the
  `OBSERVATIONS_APPROXIMATION_THRESHOLD` (default 1,000,000 rows,
  overridable via `config('sensorthings.stats.observations_approximation_threshold')`)
  and sets `observations_approximate: true`. Below the threshold the
  flag stays `false`. ADR-0020 documents the rationale.
- Observation time bounds via `MIN/MAX(phenomenon_time)` answered by
  the TimescaleDB chunk pruner against the composite
  `(datastream_id, phenomenon_time DESC)` index. The `by_day_last_7`
  histogram uses `time_bucket('1 day', phenomenon_time)` LEFT JOINed
  onto a `generate_series` grid so days with zero observations still
  appear (oldest-first per ADR-0020).
- Route stays **inside** the integration's `StaGate` read gate
  (counts can be sensitive operational data) — `sensorthings.stats`
  is intentionally NOT added to the gate's `BYPASS_ROUTES` constant.
  Callers without `sta.read` get a 403 via the OGC error envelope.
- `RouteIntrospector` learns a `MANAGEMENT_DEGRADED_ROUTES` map so
  the OpenAPI generator emits `/stats` with 200-only responses
  (no 503 variant, per spec §2) while `/health` still emits both
  200 and 503. `docs/openapi.yaml` extended with the `/stats` path
  and `Stats` schema.
- README "Management endpoints" section gains a `/v1.1/stats` row.

### Added — STA-041 `GET /v1.1/health` management endpoint

- New `HealthController` exposes `GET /v1.1/health`. Returns 200 with
  `{status, checked_at, version, checks}` when healthy, 503 with an
  additional `errors` array when any of the four runtime checks fail.
  Implements §1 of the new `docs/management-api-spec.md`.
- Four runtime checks against `pgsql_sta`:
  - `database` — `SELECT 1` bounded by Postgres `statement_timeout =
    2000`. Returns `ok` / `timeout` / `unreachable`.
  - `timescaledb_extension` / `postgis_extension` — `pg_extension`
    lookups. Returns `ok` / `missing`.
  - `migrations` — diffs the package's on-disk migration filenames
    against the `migrations` table. Returns `ok` or
    `pending: <migration_name>`.
- Route sits outside the integration's `StaGate` read gate (a portal
  can probe before any STA entity ability has been granted) but
  inside the host's `auth_middleware` group entry — the `StaGate`
  middleware in `docs/integration/` now skips routes whose name is in
  its `BYPASS_ROUTES` constant. ADR-0019 documents the boot-time /
  runtime check separation, the gate-bypass rationale, and why we
  diff files against the `migrations` table instead of booting the
  framework's migration repository.
- `RouteIntrospector` learns a `MANAGEMENT_ROUTES` map so the OpenAPI
  generator emits `/health` with refs to the handwritten `Health` and
  `HealthDegraded` schemas (preserved by `SpecMerger` because they
  are not OGC entity schemas).
- README "Endpoints" section gains a "Management endpoints" row
  describing the new route. `docs/openapi.yaml` extended with the
  `/health` path block plus `Health` and `HealthDegraded` schemas.

### Docs — STA-020 live FROST runtime diff for STA-008 + STA-010c [inferred] rows

- Executed every scenario in the STA-008 `[inferred]` table (S1-S15)
  and the STA-010c `[inferred]` table (S1-S7, S9, S10 — matrix skips
  S8) live against a freshly bootstrapped FROST docker stack
  (`fraunhoferiosb/frost-server:latest`, pulled 2026-05-21) on
  `localhost:8082` and the local STA stack on `localhost:8001`. Every
  `[inferred]` marker in `projects/tb3sensor-server/OGC-COMPLIANCE.md`
  removed; observed responses recorded; one inference correction
  documented (FROST's FoI-auto-resolution-failure path is
  deterministic 400 + fixed message, not the predicted
  "inconsistent 400/500/silent-empty"). R5.5 SQL-injection locks for
  `$select` and `$orderby` confirmed live with a post-attack
  `things` table audit (rows unchanged).
- Raw diff log committed as
  `docs/conformance/2026-05-21-frost-diff-log.json` and an HTML
  rendering at `docs/conformance/2026-05-21-frost-diff.html` as
  tender deliverable artefacts.
- Filed STA-039 (Thing↔Location HTTP attachment routes) for the
  one OGC § 8.2.1 / § 9.2.4 gap that the diff session surfaced —
  STA's Thing controller does not expose nested-POST
  `Things(N)/Locations`, inline `Locations:[]` on Thing POST/PATCH,
  or the link-only variant. Recorded under the STA-008 conformance
  section as finding 3 and as a known limitation in the
  Create-Update-Delete row of the matrix.
- No `src/` changes — STA-020 is documentation truthfulness only.
  Test count holds at 668; coverage holds at 92.0%.

### Fixed — STA-038 exclude `VerifyTest` from `Feature` testsuite to silence PHPUnit WARN

- Added `<exclude>tests/Feature/OpenApi/VerifyTest.php</exclude>` to
  the `Feature` testsuite in `phpunit.xml`. STA-037 introduced a
  dedicated single-file `OpenApiVerify` testsuite for the same file,
  causing PHPUnit to emit `Cannot add file ... as it was already
  added to test suite "Feature"` on every run. With
  `failOnWarning="true"` (already set in `phpunit.xml`), the WARN
  would fail the build under any tooling change that surfaces it;
  with the flag unset it would silently mask later real warnings.
  The `<exclude>` cleanly removes the file from the `Feature` scan
  results for `--testsuite` invocations. Full-suite coverage runs
  (which scan directories rather than honouring suite splits) still
  exercise `VerifyTest`, so test count (668) and coverage (92.0%)
  are unchanged.

### Fixed — STA-037 repair brittle `test:openapi-verify` filter + add run-time match-count oracle

- Replaced the escape-laden
  `pest --filter='Tests\\Feature\\OpenApi\\VerifyTest'`
  targeting expression in `composer test:openapi-verify` (inherited
  from STA-012's `ec4bb90`) with `pest --testsuite=OpenApiVerify`,
  backed by a new single-file `<testsuite>` entry in `phpunit.xml`.
  The old filter happened to match the intended 2 tests only because
  the JSON-encoded double-backslashes survive shell single-quote
  stripping and PCRE then accepts `\\F` / `\\V` as literal escapes —
  a coincidence verified to break the moment the doubles collapse to
  singles (`INFO No tests found.`, exit 0). The new testsuite
  invocation matches independently of escape interpretation and is
  rehome-resistant.
- Extended `tests/Architecture/FilterScriptTargetsExistTest.php`
  (STA-035) from a file-existence oracle to a run-time match-count
  oracle. Each composer script (`test:openapi-verify`,
  `test:conformance`) is now read from `composer.json`, expanded
  (`@php` → `PHP_BINARY`), dispatched through `/bin/sh -c` with
  `--list-tests` appended, and asserted to produce a non-empty test
  list. Strictly stronger than the prior file-existence check:
  catches renamed/deleted target files, removed phpunit.xml suites,
  and any regression of the targeting expression itself. Empirically
  verified to FAIL when composer.json is reverted to the brittle
  single-backslash STA-012 filter shape, and PASS once the fix is
  restored.
- Dead `**/*Test.php` glob patterns at the former lines 56-57 of
  `FilterScriptTargetsExistTest.php` were dropped during the rewrite:
  PHP's `glob()` doesn't support `**` recursive globbing, so those
  patterns silently matched nothing. The run-time `--list-tests`
  oracle subsumes the directory-walk approach entirely.

### Changed — STA-036 remove dead `$body =` locals in GeometryQueryCountTest

- Deleted the now-unread `$body = $sta->body();` (and accompanying
  `@var` docblock) at lines 48-49 and 94-95 of
  `tests/Feature/Locations/GeometryQueryCountTest.php`. STA-033's
  `$sta = sta($response);` migration routed body access through
  `$sta->value()` / `$sta->iotCount()` but conservatively preserved
  the original assignment; the local has been dead since. Pure
  dead-code cleanup — no contract changes, no `src/` touch, test
  count and coverage held.

### Added — STA-035 architecture test locks filter-script targets discoverable

- New `tests/Architecture/FilterScriptTargetsExistTest.php` (+2 tests)
  guards the two filter-based composer scripts introduced in STA-034
  against silent zero-match. If a filter target (e.g.
  `tests/Feature/OpenApi/VerifyTest.php`, or any `*Test.php` under a
  `Conformance/` directory) is renamed, moved, or deleted, Pest
  reports "No tests executed" and exits 0 — CI silently green-outs
  on a gate that has disappeared.
- Original STA-035 plan was to append `--fail-on-zero-tests` to the
  filter scripts. First dispatch (2026-05-20) discovered the flag
  doesn't exist in Pest 3.8.6 / PHPUnit 11.5.50, and the
  near-neighbour `--fail-on-empty-test-suite` does NOT fire on filter
  zero-match (PHPUnit treats "filter excluded everything" as a
  successful zero-match, not an empty suite). Re-scope: assert the
  targets exist instead, with file-existence / glob oracles that
  mirror Pest's match semantics — the architecture test fails iff
  the composer script would also match zero.
- New `tests/Architecture` testsuite registered in `phpunit.xml`; the
  single file is opted into Pest's `UnitTestCase::class` binding
  block (pure-PHP, no Testbench / Postgres needed).
- No `src/` or `composer.json` changes. Test count 666 → 668.

### Changed — STA-033 local-variable polish for repeated sta($response) calls

- Across 27 blocks in 20 feature-test files, replaced runs of 3+
  adjacent `sta($response)->accessor()` calls with a local. Two flavours:
  (a) when the SAME accessor (almost always `value()`) repeats 3+ times,
  introduce `$value = sta($response)->value();` once and index it
  directly in the subsequent `expect()` calls; (b) when 3+ DIFFERENT
  accessors fire against the same response (typically the
  `errorCode/errorTarget/errorMessage` triplet, or `body/iotCount/value`
  combos), introduce `$sta = sta($response);` once and chain `$sta->...`.
  Single or pair uses stay as-is — the threshold protects against churn
  for trivial wins.
- Each `sta($response)` call previously minted a fresh `StaResponse`
  wrapper (STA-021 chokepoint) and re-ran the lazy envelope-shape
  assertion on every access. The local-variable form keeps the
  validation side effect on the first access and avoids re-wrapping
  per index. Pure readability + runtime polish; semantics preserved.
- Files touched (test infrastructure only — no `src/` changes):
  `Datastreams/IndexTest`, `Datastreams/NestedObservationsTest`,
  `ExtensionGuardBootTest`, `FeaturesOfInterest/IndexTest`,
  `HistoricalLocations/IndexTest`, `Locations/GeometryQueryCountTest`,
  `Locations/IndexTest`, `ODataQuery/ExpandTest` (5 blocks),
  `ODataQuery/FilterExpandIntegrationTest`, `ODataQuery/FilterTest`,
  `ODataQuery/OrderByTest`, `ODataQuery/SelectTest`,
  `Observations/IndexTest` (3 blocks), `Observations/ShowTest`,
  `Observations/UpdateTest`, `ObservedProperties/IndexTest`,
  `Sensors/IndexTest`, `Things/IndexTest`, `Things/NestedLocationsTest`,
  `Things/StoreTest`. Test count unchanged at 666; coverage held at 92.0%.

### Added — STA-032 cover HasGeoJsonGeometryColumns empty-columns default branches

- New `tests/Unit/Support/Concerns/HasGeoJsonGeometryColumnsTest.php`
  (pure-PHP unit, no Postgres) locks the no-op contract of
  `Support/Concerns/HasGeoJsonGeometryColumns` for adopters that mount
  the trait without overriding `geoJsonGeometryColumns()`. Until now
  both production adopters (`Location`, `FeatureOfInterest`) declared
  non-empty lists, so the trait's default-empty path was uncovered.
- Two tiny assertions: (a) the protected-static default returns `[]`
  (reflection invocation); (b) instantiating an adopter with no
  geometry columns triggers Eloquent's lazy trait-boot and the boot
  hook short-circuits before `addGlobalScope(...)`, so no
  `sta.geojson-geometry` scope is registered. Together they cover the
  two formerly-uncovered lines in the trait.
- `tests/Pest.php` opts the new file into the `UnitTestCase` binding
  block (pure-PHP, no Testbench container needed).
- No `src/` changes. Test count + 2.

### Changed — STA-034 route CI workflow through composer scripts (close memory-limit bypass)

- `.github/workflows/ci.yml` now invokes the four gate steps through
  `composer` instead of `vendor/bin/...` directly. STA-031 baked
  `--memory-limit=2G` / `-d memory_limit=2G` into the composer scripts
  but CI was still calling the binaries directly, bypassing the
  bake-in. Coverage runs (`vendor/bin/pest --coverage --min=85`) were
  the exact OOM-prone invocation STA-029 documented, and PHPStan at
  `level=max` would silently OOM on the next baseline tightening.
- PHPStan step now runs `composer stan -- --no-progress`; the existing
  `composer stan` script already carries `--memory-limit=2G` and
  Composer's `--` pass-through forwards `--no-progress` to PHPStan
  unchanged. Local DX is unaffected — `composer stan` still shows the
  TTY progress bar.
- OpenAPI drift step now runs `composer test:openapi-verify`; the new
  script filters on `Tests\Feature\OpenApi\VerifyTest` (the same Pest
  pattern the CI line used) and carries the `@php -d memory_limit=2G`
  prefix.
- Pest coverage step now runs `composer test:coverage` (no change to
  the script body — only the invocation routing changes).
- Nightly conformance step now runs `composer test:conformance`; the
  new script filters on `Conformance` (matching the previous CI
  filter) and carries the `@php -d memory_limit=2G` prefix.
- One source of truth for memory limits across local and CI gate
  invocations. Future bumps live in `composer.json` only; the CI
  workflow no longer needs to change in lock-step.
- No `src/` or `tests/` changes; pure tooling hygiene. All gates
  re-run from a clean tree: PHPStan zero errors, Pint zero diff,
  Rector zero suggestions, Pest 664 tests green at 92.0% coverage.

### Changed — STA-031 bake memory limits into composer scripts (CI OOM hygiene)

- `composer.json::scripts.stan`, `scripts.stan:src`, `scripts.stan:tests`,
  and `scripts.stan:baseline` now pass `--memory-limit=2G` to
  `vendor/bin/phpstan`. PHPStan's default of PHP's `memory_limit` (128M
  on a stock CLI) is insufficient for the current `src/` + `tests/`
  surface at `level=max`; STA-024, STA-026, and STA-029 each had to
  supply the flag manually to complete gates locally, and CI would
  silently OOM without it. 2G matches the safety margin we already use
  for Pest coverage and leaves headroom for the next two epics of
  surface growth.
- `composer.json::scripts.test` and `scripts.test:coverage` now prefix
  Pest with `@php -d memory_limit=2G` so coverage reporting (xdebug
  driver) does not OOM under the cumulative 664-test suite. STA-029
  noted the manual `-d memory_limit=2G` requirement; baking it into the
  scripts removes the implicit dependency on the developer's local
  `php.ini`.
- `scripts.test:fast` (no coverage) is intentionally left at the
  defaults — without xdebug coverage instrumentation, 128M is
  comfortably sufficient and the lower limit catches accidental
  memory leaks in the source tree faster.
- PHPStan 2.x does not expose a `parameters.memoryLimit` key in
  `phpstan.neon`; the `--memory-limit` CLI flag is the canonical
  mechanism. The script edit therefore covers every composer-invoked
  PHPStan path; direct `vendor/bin/phpstan` invocations still need
  the flag manually (documented under each script in this entry as
  a reminder).
- No `src/` or `tests/` changes; pure tooling hygiene. All gates
  re-run from a clean tree against the STA-029 baseline: PHPStan zero
  errors, Pint zero diff, Rector zero suggestions, Pest 664 tests
  green at 92.0% coverage.

### Changed — STA-029 pervasive typed-accessor adoption across Feature tests

- 37 files under `tests/Feature/**/*Test.php` now route OGC envelope reads
  through the typed `StaResponse` accessors introduced in STA-021/STA-025
  (`iotCount()`, `iotNextLink()`, `iotId()`, `iotSelfLink()`, `value()`,
  `errorCode()`, `errorTarget()`, `errorMessage()`) instead of indexed
  `$body[...]` access. Surgical, behaviour-preserving substitution:
  `$body = sta($response)->body();` is retained where the test still needs
  the raw envelope (absence assertions like
  `expect($body)->not->toHaveKey('@iot.nextLink')`, or reads of
  non-envelope OGC fields like `name`, `description`, navigation links,
  GeoJSON sub-objects). Where the substitution drained every `$body`
  reference inside an `it(...)` block, the now-unused
  `$body = sta($response)->body();` line is removed for brevity (65
  drops across the suite).
- `phpstan-baseline.neon` regenerated: cluster #1
  (`offsetAccess.nonOffsetAccessible`) drops from 298 errors / 142
  entries to 112 errors / 67 entries (-62%). The remaining 64 Feature
  errors live in deep chained reads (`$body['value'][0]['Datastreams']
  ['value'][0]['name']`, GeoJSON `['location']['type']` /
  `['feature']['coordinates']`) where the chain crosses
  `array<string, mixed>` into `mixed`; STA-021 chokepoint discipline
  keeps the wrapper API narrow rather than minting new accessors per
  inner-field shape. The remaining 48 Unit errors are
  `tests/Unit/OpenApi/*Test.php`, out of scope for this epic (no
  `sta()` use).
- Coverage holds at 92.0% line (≥ 85% gate, unchanged from STA-026).
- Test count unchanged at 664; no new tests added (no new typed
  accessors were minted — the 5+ call-site threshold from the epic
  brief was not met by any single OGC field on the entity envelope
  beyond what STA-021/STA-025 already covered).
- No `src/` changes; pure test infrastructure migration.

### Added — STA-026 explicit count-query lock under `HasGeoJsonGeometryColumns`

- `tests/Feature/Locations/GeometryQueryCountTest.php` — new test
  `counts Locations under the HasGeoJsonGeometryColumns trait without
  erroring` asserts `Location::query()->count() === 3` after seeding
  three rows via `LocationFactory`, then locks the SQL shape via the
  query log: exactly one statement, `select count(*)` present,
  `ST_AsGeoJSON` absent. The interaction was empirically working since
  STA-019 (the paging controller's `@iot.count` path exercises it on
  every collection request) but no test explicitly pinned the contract.
  Closes STA-019 Review Recommendation #1.
- `docs/adr/0014-geometry-cast-query-rewrite.md` — Consequences section
  amended (Neutral) to document the Eloquent aggregate-path behaviour:
  `Builder::aggregate()` stores the aggregate spec on the underlying
  query, the grammar emits *only* the aggregate, and the trait's
  `addSelect()` therefore does not leak into the count SQL.
- No `src/` changes; pure test + ADR addition.

### Changed — STA-024 re-homes integration-style tests out of `tests/Unit/` (bundles STA-030)

- `tests/Unit/ODataParser/{ExpandPlannerTest,OrderByPlannerTest,QueryBuilderVisitorTest}.php`,
  `tests/Unit/Support/Casts/PostGisGeometryTest.php` and
  `tests/Unit/Exceptions/ValidationExceptionTest.php` move to the mirrored paths
  under `tests/Feature/Integration/`. All five were tagged "integration outliers
  living under `tests/Unit/` for historical reasons" in the Pest binding split
  introduced by STA-015 — they call `artisan('migrate', ...)`, write rows
  through factories against the real `pgsql_sta` Postgres, or otherwise resolve
  services from the Laravel container. Re-homing them aligns the physical
  layout with what the test suite already declared. `git mv` preserves history.
- `tests/Pest.php` — drops the five corresponding per-file
  `uses(TestCase::class)->in(...)` overrides (now covered by the blanket
  `->in('Feature')` binding), removes the STA-015 historical-reasons comment,
  and adds `Unit/Exceptions/ForbiddenExceptionTest.php` to the `UnitTestCase`
  opt-in block (STA-016 carryover — the test inherited Pest's default base
  which happened to work but violated the STA-015 explicit-binding convention).
- `tests/Feature/Integration/ODataParser/QueryBuilderVisitorTest.php`
  (STA-030) — gains a `beforeEach` that runs `artisan migrate` and
  `TRUNCATE … RESTART IDENTITY CASCADE` on the things-graph. PHPUnit runs in
  random order, and the two cases that call `ThingFactory::create()` make
  order-sensitive assertions (`->toBe(['Alpha'])`) that were not isolated
  from rows left by sibling spec files. Mirrors the canonical idiom used in
  `tests/Feature/Things/*` and the sibling `ExpandPlannerTest`.
- No `src/` changes. Test count and coverage threshold preserved.

### Added — STA-025 generic 500 path emits the OGC error envelope

- `src/Exceptions/UnexpectedException.php` — new `StaException` subtype
  carrying code `STA-500-UNEXPECTED` and HTTP status 500. The static
  factory `fromThrowable(Throwable, bool $debug)` wraps any inbound
  exception and chooses the envelope `message` based on the debug flag:
  generic `"An unexpected server error occurred."` when off; class FQN
  + exception message + `file:line` when on. Stack traces are never
  emitted into the envelope (security — would leak internal paths).
- `src/SensorThingsServiceProvider.php::registerExceptionRenderer` —
  second `renderable` callback typed `Throwable` converts non-
  StaException errors into `UnexpectedException` and dispatches through
  the existing `StaExceptionRenderer`. The callback explicitly skips
  `StaException` (already handled by the first callback) and
  `HttpExceptionInterface` (Laravel's status-aware exceptions like
  `NotFoundHttpException` keep their default rendering). Single
  rendering chokepoint preserved.
- `tests/Feature/ErrorHandlingTest.php` — the STA-017 DB-fault case is
  extended to assert the full OGC envelope shape (was: status-only).
  New companion test asserts the `APP_DEBUG=true` message variant
  embeds the triggering class + file:line and omits stack traces.
- `tests/Unit/Exceptions/UnexpectedExceptionTest.php` — three unit
  cases lock the factory contract (debug-on message format, debug-off
  generic message, target key omission in the rendered envelope).
- `projects/tb3sensor-server/OGC-COMPLIANCE.md` — error envelope table
  gains an "Error code" column and an explicit row for the new
  generic 500 envelope.

### Changed — STA-023 PHPStan extension rebinds Pest closure `$this` to `Tests\TestCase`

- `src/Support/Phpstan/PestClosureThisRebinding.php` — implements
  PHPStan's `FunctionParameterClosureThisExtension` interface. Pest
  declares its closure parameter with
  `@param-closure-this PHPUnit\Framework\TestCase`, but the actual
  binding at runtime is the project-local `Tests\TestCase` (Orchestra
  Testbench → Laravel TestCase). The extension overrides the closure-
  this type for `it()`, `test()`, `beforeEach()`, `afterEach()` and
  `describe()` at the analyser layer — well after PHPStan's symbol
  resolution, sidestepping the stub-file failure mode documented in
  STA-014. PHPStan-only artefact; zero runtime impact.
- `phpstan.neon` — registers the extension via `services:` with the
  TestCase FQN passed as a constructor argument. The extension is
  project-agnostic: any Laravel + Pest project swaps the one string
  and re-tags the service.
- `tests/Unit/Support/Phpstan/PestClosureThisRebindingTest.php` —
  18 Pest tests (22 assertions) lock the contract: supported function
  matrix, case-insensitive name matching, parameter-name filter
  (`closure` / `tests`), graceful fallback when the configured FQN is
  unresolvable, project-agnostic constructor injection.
- `tests/Pest.php` — opts the new test into `UnitTestCase` per the
  STA-015 per-file binding discipline.
- Baseline shrinks from 1,341 to 386 occurrences (**955 drained**),
  from 603 to 191 entries. The `method.notFound` cluster (461
  occurrences from Pest's PHPUnit binding) is fully eliminated; the
  `method.nonObject` cluster drops from 488 to 5 as a knock-on (most
  of it was downstream of `$this->artisan()->run()` chains where the
  head call's `method.notFound` had propagated `mixed` through the
  chain). Coverage holds at 91.9% with the new extension itself at
  100%.
- ADR-0017 captures the extension-vs-stub rationale and the
  defensive `hasClass()` guard.

### Changed — STA-022 typed factory wrappers drain the `Model::getKey()` mixed cluster

- `tests/Factories/{Thing,Location,HistoricalLocation,Sensor,ObservedProperty,Datastream,Observation,FeatureOfInterest}Factory.php`
  — one typed factory per OGC entity. Each `create(array $overrides = [])`
  returns the typed concrete model so `$thing->id` is `int` without
  going through `Model::getKey(): mixed`. Sensible defaults are
  supplied for required columns; FKs are passed via `$overrides`.
- `tests/Unit/Factories/FactoriesShapeTest.php` — eight unit tests
  assert each factory's typed return + integer primary key against a
  real Postgres round-trip. Opted into the Testbench `TestCase` per
  STA-015 discipline.
- All 62 affected feature + unit tests migrated from inline
  `Entity::query()->create([...])->getKey()` to
  `EntityFactory::create([...])->id`. Fixture-builder helpers
  (`make*Fixture()`) annotated with `@return array{...}` shapes so
  array destructuring (`[$thing, $sensor] = makeFixture()`) keeps
  the concrete types through PHPStan's narrowing.
- Baseline shrinks from 1,652 to 1,341 occurrences (**311 drained**).
  The `getKey()` cluster (109 occurrences across 14 entries) is
  fully eliminated. Chain effects on `cast.int`, `binaryOp.invalid`,
  and `property.nonObject` account for the rest. Coverage holds at
  91.9% (unchanged — pure test-infra change, `src/` untouched).

### Changed — STA-021 typed JSON test helper drains the `TestResponse::json()` baseline cluster

- `tests/Support/StaResponse.php` — typed wrapper that isolates
  Laravel's `TestResponse::json(): mixed` to a single chokepoint.
  Exposes `body()`, `iotId()`, `iotSelfLink()`, `iotCount()`,
  `iotNextLink()`, `value()`, `errorCode()`, `errorTarget()`,
  `errorMessage()` accessors; each asserts the OGC envelope shape so
  malformed responses surface as descriptive PHPUnit assertions
  instead of silent `null`s.
- `tests/Support/helpers.php` — global `sta(mixed): StaResponse`
  factory, autoloaded via `composer.json::autoload-dev.files`. The
  one `mixed`-typed entry point swallows the Pest closure binding
  problem so the rest of `tests/` stays PHPStan-clean at level max.
- `tests/Unit/Support/StaResponseTest.php` — 13 unit tests covering
  the shape-assertion contract (happy paths return correct primitive
  types; malformed envelopes raise descriptive failures with
  searchable substrings).
- All `tests/Feature/**/*Test.php` (71 files) migrated from
  `$response->json(...)` to the typed chokepoint. The cluster #1
  baseline drain (`offsetAccess.nonOffsetAccessible`, `binaryOp.invalid`
  on concat-with-mixed, `cast.int` on `@iot.id`) shrinks the PHPStan
  baseline from 1,009 to 706 entries (303 fewer; **869 fewer
  individual occurrences** when each entry's `count:` is summed).
  Cluster #2 (`method.nonObject` from `$response->getJson()` etc.) is
  STA-023 territory and remains baselined.

### Added — STA-013 OGC conformance test suite runner

- `php artisan sta:conformance` — drives the OGC SensorThings API
  conformance scenarios against a live server, writes an HTML report,
  and (with `--update-matrix`) updates the conformance matrix in
  `projects/tb3sensor-server/OGC-COMPLIANCE.md`. Replaces the manual
  FROST-diff workflow that STA-002 through STA-010 ran by hand
  (QUALITY-GATES.md Gate 3 is now a single command).
- `src/Services/Conformance/` — `ConformanceRunner`, `HtmlReporter`,
  `MatrixUpdater`, `StaClient`, `Scenarios/*Scenario` (nine
  scenarios: Core/Sensing, Resource path, Request encoding, Response
  encoding, CUD, `$filter`, `$expand`, `$orderby`, `$select`). Each
  scenario implements `ConformanceScenarioContract` and runs
  hermetic fixture setup + teardown through the STA client; the
  runner is implementation-agnostic so `--server=` can point at any
  STA endpoint (FROST-PLUS, future testbed entrants).
- `docs/adr/0016-conformance-runner.md` — design rationale, evaluated
  alternatives (subprocess to Java teamengine, in-process serve --
  daemon), and the MatrixUpdater idempotence contract.
- `tests/Unit/Conformance/{ConformanceRunner,HtmlReporter,MatrixUpdater}Test.php`,
  `tests/Unit/Conformance/Scenarios/ScenariosTest.php`,
  `tests/Feature/Conformance/RunnerIntegrationTest.php` — full coverage
  of the new surface using `Http::fake()` so the suite stays under the
  Pest fast path.
- CI: new `conformance` job in `.github/workflows/ci.yml` (nightly
  cron only — FROST is too slow for per-PR runs; Pest's OGC checks
  continue to gate PRs).

### Added — STA-012 automated OpenAPI generator + verifier

- `php artisan sta:openapi:generate` — regenerates `docs/openapi.yaml`
  from route + resource introspection. `--dry-run` prints to stdout
  instead of writing the file; `--output=PATH` overrides the default
  destination.
- `php artisan sta:openapi:verify` — exits non-zero on structural drift
  between the committed spec and the generated one. This replaces the
  manual review step in QUALITY-GATES.md Gate 4.
- `src/Services/OpenApi/{OpenApiSchemaContract,SchemaBuilder,RouteIntrospector,SpecMerger,SpecGenerator}` —
  the services that compose into the generation pipeline. Each entity
  Resource now implements `OpenApiSchemaContract::openApiSchema()`,
  colocating the response schema declaration with the emission code
  (ADR-0015).
- CI: new `openapi-sync` job in `.github/workflows/ci.yml` runs the
  verify step against the live route table so drift is caught at PR
  time.
- `tests/Unit/OpenApi/{SchemaBuilder,RouteIntrospector,SpecMerger}Test.php`
  and `tests/Feature/OpenApi/{Verify,Generate}Test.php` cover the new
  surface.
- `docs/openapi.yaml` — regenerated from code via the new pipeline.
  Handwritten descriptions, examples, info/servers blocks, the
  `components.parameters` block and narrative `*Write` schemas are
  preserved by SpecMerger.
- `docs/adr/0015-openapi-generator.md` — captures the contract-based
  introspection choice and the SpecMerger overlay policy.
- `tests/Unit/OpenApiRequiredFieldsTest.php` (STA-018) — converted to a
  thin smoke test that points at the new VerifyTest. The fixture-style
  guard's mechanism is superseded by the verifier; the file is kept so
  `git blame` survives the STA-018 → STA-012 evolution.

### Added — STA-010c OData `$select` projector + `$orderby` planner (final slice of STA-010)

- `Parser::parseSelect(string): SelectList` — comma-separated property
  names; rejects nested paths (`Datastream/name`) at parse time per
  RULES.md R5.4. New AST node `Ast\SelectList`.
- `Parser::parseOrderBy(string): OrderByList` — comma-separated
  `<property> [asc|desc]` pairs; defaults direction to `asc`; rejects
  nested paths and non-`asc`/`desc` direction tokens. New AST nodes
  `Ast\OrderByItem` (with `ASC`/`DESC` class constants) + `Ast\OrderByList`.
- `Services/ODataParser/SelectProjector` — pure-PHP projector. Validates
  the parsed `$select` against the entity's `odataProperties()` allowlist
  (reused — selectable = filterable by policy) and folds in the planner's
  expanded relations per OGC § 9.4.4 ("$expand implies inclusion"). Returns
  the OGC property names a Resource should keep.
- `Services/ODataParser/OrderByPlanner` — applies the parsed `$orderby`
  against an Eloquent builder via parameter-safe `orderBy($column,
  $direction)` calls. `$column` is resolved through the entity-owned
  allowlist values (never user input); `$direction` is one of two literal
  strings validated at parse time. R5.5 SQL-injection chokepoint for
  `$orderby`.
- `Http/Resources/EmitsSelectedProperties` — NEW sibling trait of
  `EmitsExpandedRelations`. Per the STA-010b review architectural decision
  the two traits handle orthogonal concerns: expand decides link vs inlined
  per navigation; select decides include vs omit per key. Every Resource +
  Collection composes both. Mandatory bookkeeping (`@iot.id`,
  `@iot.selfLink`) always emits; clients cannot opt out. Unselected
  navigation links are dropped per OGC § 9.4.4.
- `Exceptions/ODataParseException::forOption(target, message, position)` —
  new generic factory consumed by the threaded Lexer. The four typed
  factories (`forFilter` / `forExpand` / `forSelect` / `forOrderBy`) remain
  for compile-time-known callers.
- `Lexer` constructor — new `target: string` parameter (default `'$filter'`
  for backward compatibility) threaded into every lex-time throw via the
  new generic factory. Pre-STA-010c lex errors during a `$select` /
  `$orderby` / `$expand` pass were mis-attributed to `$filter`; the OGC
  envelope's `target` now correctly names the driving option.
- `HandlesODataQuery` lifecycle extended: `$filter` → `$expand` → `$select`
  + `$orderby` → paging. New helpers `selectedProperties()`,
  `hasClientOrderBy()`, `applyDefaultOrderBy(builder, request, column)`.
  Controllers thread `$collection->selected(...)` alongside `expanded(...)`;
  default `orderBy('id')` is skipped when client supplied `$orderby` so the
  planner-driven sort stands alone.
- `mergeODataIntoPaging` carries `$select` + `$orderby` into the OGC
  `@iot.nextLink` so paginated clients keep the active options across
  collection boundaries.
- OpenAPI: `$select` and `$orderby` parameters added to every collection
  endpoint with the OGC § 9.4.4 / § 9.4.5 grammar references.
- Tests:
  - Unit — `LexerTest.php` adds the target-threading assertion;
    `SelectProjectorTest.php` (new) covers projection, expand-implies-
    include, unknown property + nested-path rejection;
    `OrderByPlannerTest.php` (new) covers single/multi/default direction,
    PascalCase → snake_case allowlist resolution, all parse-error paths,
    AST direction exposure.
  - Feature — `tests/Feature/ODataQuery/SelectTest.php` (new) — Things
    HTTP coverage including the `$select` + `$expand` combination, the
    navigation-link-drop semantics, and `@iot.nextLink` carry-through;
    `tests/Feature/ODataQuery/OrderByTest.php` (new) — Things (string) +
    Observations (datetime on hypertable) coverage including default
    direction, composite sort, `@iot.nextLink` carry-through.
  - Security — `tests/Feature/ODataQuery/SecurityTest.php` extended with
    `$orderby` + `$select` injection scenarios — table count preserved,
    no SQL executed; both options surface STA-400 with the correct
    `target`.
  - Existing — `UnsupportedOptionsTest.php` flipped: `$select` / `$orderby`
    now succeed; the file retains positive locks confirming the deferral
    path is gone for all four OData options.
- ADR-0013 Subsequent Revisions section appended with the STA-010c grammar,
  BNF, the sibling-trait architectural decision, the Lexer-target-threading
  fix carryover, and the Resource-layer-vs-SQL projection trade-off
  justification.

### Added — STA-010b OData `$expand` (planner + nested options + multi-segment `$filter`)

- Lexer extensions for the inner-option grammar: `Semicolon` (`;` separator), `Equals` (`=` assignment), `DollarIdentifier` (`$top`, `$filter`, …). Top-level `$filter` tokenisation is unchanged — these tokens never appear in `$filter` syntax.
- `Parser::parseExpand()` static entry point — returns `list<ExpandItem>`. Grammar additions documented in ADR-0013 Subsequent Revisions: `expandList`, `expandItem` (path + optional `( … )` group), and `expandOptions` (`;`-separated `$<name>=<value>`). Implements `$filter`, `$top`, `$skip`, `$count`, nested `$expand`. Syntactically accepts `$select` / `$orderby` so the planner can surface a clean "deferred to STA-010c" STA-400 instead of a silent ignore.
- `Ast\ExpandItem` node carrying the navigation path + parsed inner options. The `$expand` AST is not visited by `NodeVisitor` — `$expand` is planned (joins + eager loads), not interpreted as a boolean expression.
- `OdataExpandableEntity` interface (sibling of STA-010a's `OdataFilterableEntity`) declaring per-entity allowlist for expansion: `Thing → Datastreams/Locations/HistoricalLocations`, `Location → Things/HistoricalLocations`, `HistoricalLocation → Thing/Locations`, `Datastream → Thing/Sensor/ObservedProperty/Observations`, `Sensor → Datastreams`, `ObservedProperty → Datastreams`, `Observation → Datastream/FeatureOfInterest`, `FeatureOfInterest → Observations`. Unknown navigations rejected at STA-400 before any Eloquent call (RULES.md R5.4).
- `Services/ODataParser/ExpandPlanner` — walks the parsed expand AST, emits `with([relation => closure])` per item, applies inner `$filter` through the same `QueryBuilderVisitor` chokepoint (R5.5 — nested-filter SQL-injection guard is the same), applies inner `$top`/`$skip` with `take()`/`skip()`, recurses for nested `$expand` up to `sensorthings.odata.expand_max_depth` (default `2`). Default per-relation cap from `sensorthings.odata.expand_default_top` (default `100`).
- `QueryBuilderVisitor` multi-segment property-ref extension — `?$filter=Datastreams/name eq 'X'` resolves to `whereHas('datastreams', fn ($q) => $q->where('name', '=', 'X'))`. Recursion walks the related entity's own `propertyMap` + `navigationMap`. The STA-010a "deferred to STA-010b" error message is gone.
- `Http/Resources/EmitsExpandedRelations` trait — every Resource + Collection opts in. The trait routes navigation-property emission between `<Rel>@iot.navigationLink` (default) and an inlined `<Rel>` payload (OGC collection envelope for to-many, full entity for to-one) based on the controller-stashed expanded set.
- `HandlesODataQuery` trait wires `$expand`: parses, plans, stashes the resolved top-level navigation list on the `Request` (controllers are `final readonly` so the trait cannot own mutable state), threads it into the response Collection via `expanded(...)`. `$expand` is carried into the `@iot.nextLink` alongside `$filter`.
- All 8 entities now implement `OdataExpandableEntity`. All 8 controllers' `index` (+ each nested `forX`) propagate the expanded set to the resulting Collection.
- `config/sensorthings.php` — new `odata.expand_max_depth` (default 2) and `odata.expand_default_top` (default 100) keys.
- OpenAPI: `$expand` parameter added to every collection endpoint with the full grammar reference (OGC § 9.4.3 + ADR-0013 Subsequent Revisions).
- Tests:
  - Unit — `tests/Unit/ODataParser/LexerTest.php` adds the new-token coverage; `ParserTest.php` adds the full `$expand` parse surface (single, comma list, inner-option sweep, malformed/duplicate/depth-violation); `ExpandPlannerTest.php` (new) covers relation resolution, depth limit, option application, deferred-option errors; `QueryBuilderVisitorTest.php` swaps the STA-010b deferral test for the now-resolving multi-segment whereHas case.
  - Feature — `tests/Feature/ODataQuery/ExpandTest.php` (new) — 11 HTTP-level scenarios: single, comma, nested `$top`, nested `$filter`, multiple inner options, nested `$expand`, depth-limit breach, unknown navigation, `@iot.nextLink` round-trip, inverse navigation (`Datastreams?$expand=Thing`), `$select` deferral inside expand; `FilterExpandIntegrationTest.php` (new) — multi-segment outer `$filter` lands.
  - Security — `tests/Feature/ODataQuery/SecurityTest.php` extended with the load-bearing nested-`$filter` injection test (`$expand=Datastreams($filter=name eq '; DROP TABLE datastreams;--')` — table count unchanged, no SQL executed).
  - Existing — `UnsupportedOptionsTest.php` drops the `$expand` deferral assertion (now supported) and retains the `$select` / `$orderby` STA-010c locks.

### Added — STA-008 Observation entity + TimescaleDB hypertable

- `Observation` Eloquent entity bound to `pgsql_sta`, with explicit `$fillable` (`datastream_id`, `feature_of_interest_id`, `phenomenon_time`, `result_time`, `result`, `result_quality`, `parameters`), `belongsTo(Datastream)` + `belongsTo(FeatureOfInterest)` relations, `datetime` casts on `phenomenon_time` / `result_time`, `JsonObject` cast on `result_quality` / `parameters` (ADR-0006), and **no cast** on `result` — per OGC § 8.2.7 the value is free-form per OMS (scalar, string, vector, complex Map). The resource decodes `getRawOriginal('result')` at emission time so scalar results survive unmolested (ADR-0011 decision #1).
- `ObservationController` providing the six OGC CRUD endpoints plus two nested-path actions (`forDatastream`, `forFeatureOfInterest`).
- `FeatureOfInterestController::forObservation` — first singleton-`'show'` adopter of ADR-0008's nested-path macro forward-design. Returns the single FoI associated with an Observation (NOT a collection envelope).
- `StoreObservationRequest`, `UpdateObservationRequest`, `ReplaceObservationRequest` extending `StaFormRequest`. `phenomenonTime` validated as ISO 8601 instant OR interval via a new `Iso8601TimeOrInterval` rule; `result` required (`present` admits falsy/zero/empty payloads); `Datastream@iot.id` required + existence-checked via the STA-004 `IotIdReference` rule; `FeatureOfInterest@iot.id` optional — when absent the controller auto-resolves per OGC § 10.2.1.
- `FeatureOfInterestResolver` service implementing OGC § 10.2.1 auto-derivation: snapshot the Datastream's Thing's most-recently-attached Location into a fresh FoI row (ADR-0012). Throws STA-409 with `target: FeatureOfInterest` via the new `ConflictException::forFoiAutoResolveMissingLocation` factory when the Thing has no Locations.
- `ObservationStore` service — TimescaleDB-aware persistence seam. Carries `bulkInsert()` for the future bulk-POST endpoint (Could-Have separate ticket) and `byDatastreamInWindow()` for hypertable chunk-pruned time-window scans.
- `ObservationResource` / `ObservationCollection` emitting the OGC PascalCase shape with `@iot.id`, `@iot.selfLink`, `phenomenonTime`, `resultTime`, `result` (raw decoded), `resultQuality`, `validTime` (always `null` for v1), `parameters`, `Datastream@iot.navigationLink`, `FeatureOfInterest@iot.navigationLink`.
- Migration: `2026_05_19_000800_create_observations_table` on `pgsql_sta` creates the table with composite PK `(id, phenomenon_time)`, converts it into a TimescaleDB hypertable on `phenomenon_time` with `chunk_time_interval => INTERVAL '1 day'`, attaches the dedicated `observations_id_seq` after `create_hypertable` (the conversion is cleaner against a plain BIGINT column), and adds the composite index `observations_datastream_phenomenon_time_idx` on `(datastream_id, phenomenon_time DESC)` for the dominant access pattern. Both FKs are `ON DELETE RESTRICT` (mirrors STA-005). Reversible — `down()` drops the table; TimescaleDB drops the hypertable + chunks automatically.
- FK pre-checks: `DatastreamController::destroy` and `FeatureOfInterestController::destroy` now return STA-409 with `target: <Set>(N)` when dependent Observations exist (same pattern as STA-005's Thing/Sensor/ObservedProperty pre-checks for dependent Datastreams).
- Routes: `Route::staResource('Observations', ObservationController::class)` plus three nested routes — `Datastreams({id})/Observations` (collection), `FeaturesOfInterest({id})/Observations` (collection), `Observations({id})/FeatureOfInterest` (singleton, first ADR-0008 `'show'` adopter).
- Pest coverage: Observations CRUD (5 files — `Index`, `Show`, `Store`, `Update`, `Destroy`); `HypertableSmokeTest` (asserts hypertable registration in `timescaledb_information.hypertables`, chunk creation on insert, composite index presence in `pg_indexes`); `FoiAutoResolveTest` (auto-resolve success, auto-resolve failure → STA-409, explicit FoI override); `InverseFoiTest` (singleton nested-path shape + missing-parent STA-404); `Datastreams/NestedObservationsTest` + `FeaturesOfInterest/NestedObservationsTest` (parent collection paths). Bidirectional route-name locks added for all 6 entity-set routes plus the 3 new nested routes; STA-009's two negative-presence assertions flipped to positive presence locks.
- OpenAPI spec: `/Observations`, `/Observations({id})`, plus the three nested paths. `Observation`, `ObservationWrite`, `ObservationCollection` schemas. The `FeatureOfInterest@iot.id` description on `ObservationWrite` documents the OGC § 10.2.1 auto-resolution behaviour.
- ADRs: `0011-observation-hypertable.md` (chunk interval, partition key, composite PK + sequence wiring, rejected alternatives, retention policy); `0012-foi-auto-resolution.md` (resolution algorithm, snapshot-at-insert semantics, deduplication out of scope, STA-422 vs STA-409 split).

### Added — STA-009 FeatureOfInterest entity (second PostGIS geometry adopter)

- `FeatureOfInterest` Eloquent entity bound to `pgsql_sta`, with explicit `$fillable` (`name`, `description`, `encoding_type`, `feature`, `properties`), `PostGisGeometry` cast on `feature` (ADR-0007 — second adopter after Location; confirms the cast generalises) and the shared `JsonObject` cast on `properties` (ADR-0006).
- `FeatureOfInterestController` providing the six OGC CRUD endpoints — `index`, `show`, `store`, `update`, `replace`, `destroy`. **No nested-path actions** today: OGC § 8.2.8 has two navigation paths (`Observations({id})/FeatureOfInterest` singleton + `FeaturesOfInterest({id})/Observations` collection) that both depend on the Observation entity (STA-008). Registering them today would yield routes that always 404 because the dependent entity does not exist; STA-008 wires them when it implements Observation.
- `StoreFeatureOfInterestRequest`, `UpdateFeatureOfInterestRequest`, `ReplaceFeatureOfInterestRequest` extending `StaFormRequest`. `feature.type` enum-locked via `Rule::in([...])` against the seven `GeoJsonGeometry.type` values — second adopter of STA-003's enum-lock pattern (ADR-0007 § Subsequent revisions); SQL-injection-shaped types reach STA-422 before the cast layer. `encodingType` reuses the existing `LocationEncodings::supported()` registry (Option A — shared registry per OGC § 8.2.2 / § 8.2.8 same media type set; documented inline in the FormRequest for the future fork-if-divergent path). `description` follows STA-006/007's stricter PATCH pattern (`['sometimes', 'required', 'string']`) — OGC § 8.2.8 marks it Mandatory; a PATCH cannot legally blank it.
- `FeatureOfInterestResource` / `FeatureOfInterestCollection` emitting the OGC PascalCase shape with `@iot.id`, `@iot.selfLink`, `name`, `description`, `encodingType`, `feature` (GeoJSON via the cast), `properties` (Map via the shared `mapShape()` helper), and `Observations@iot.navigationLink`. The Observations link target resolves to 404 until STA-008 — same forward-going pattern as the `Datastreams@iot.navigationLink` emission Sensors/ObservedProperties carried since STA-006/007 (now resolves).
- Migration: `2026_05_19_000700_create_features_of_interest_table` on `pgsql_sta` with `id`, `name` VARCHAR(255) NOT NULL, `description` TEXT NOT NULL (OGC § 8.2.8 Mandatory), `encoding_type` VARCHAR(255) NOT NULL, `feature` `geometry(Geometry, 4326)` NOT NULL (added via raw DDL after the `Schema::create` call — same pattern as `locations.location`), `properties` JSONB DEFAULT `'{}'` NOT NULL, timestamps. GIST index `features_of_interest_feature_gix` on `feature`. Reversible.
- Routes: `Route::staResource('FeaturesOfInterest', FeatureOfInterestController::class)`. Routes/sta.php documents the deferred nested routes inline with a STA-008 reference.
- Pest coverage: FeaturesOfInterest CRUD (5 files — `Index`, `Show`, `Store`, `Update`, `Destroy`); `GeometryRoundTripTest` (Point/Polygon/MultiPolygon byte-identical round-trip + GIST index assertion); `GeometryTypeValidationTest` (SQL-injection-shaped `feature.type` + happy-path enum sweep — verbatim mirror of STA-003's pattern); `PropertiesShapeTest` (three raw-body scenarios for `"properties":{}` lock per ADR-0006); bidirectional route-name locks for all 6 entity-set routes plus a forward-going lock that the deferred `sensorthings.Observations.FeatureOfInterest.show` and `sensorthings.FeaturesOfInterest.Observations.index` routes are not registered today.
- OpenAPI spec: `/FeaturesOfInterest`, `/FeaturesOfInterest({id})` paths plus `FeatureOfInterest`, `FeatureOfInterestWrite`, `FeatureOfInterestCollection` schemas. `FeatureOfInterest` schema lists every emitted key (including `Observations@iot.navigationLink`) in `required` per the STA-006 forward-going pattern. The spec description for `/FeaturesOfInterest` documents the deferred Observation-dependent navigation routes with a STA-008 pointer.
- No new ADR — this entity is pure pattern reuse of STA-003's PostGIS + STA-004's encoding-registry sharing.

### Deferred (intentional)

- Observation entity + `Observations({id})/FeatureOfInterest` singleton inverse navigation route + `FeaturesOfInterest({id})/Observations` collection navigation route — STA-008. The `Observations@iot.navigationLink` is emitted per OGC § 8.2.8 today; the target resolves to 404 until STA-008.
- Auto-derivation of FoI from a Thing's Location on Observation insert — STA-008's `FeatureOfInterestResolver` service.

### Added — STA-005 Datastream entity (Thing × Sensor × ObservedProperty pivot)

- `Datastream` Eloquent entity bound to `pgsql_sta`, with explicit `$fillable` (`name`, `description`, `unit_of_measurement`, `observation_type`, `observed_area`, `properties`, `thing_id`, `sensor_id`, `observed_property_id`), `belongsTo(Thing/Sensor/ObservedProperty)` relations, `JsonObject` cast on both `unit_of_measurement` and `properties` (ADR-0006 — two adopters in one entity), and `PostGisGeometry` cast on `observed_area` (ADR-0007). The derived `phenomenonTime` and `resultTime` per OGC § 8.2.4 are **not** stored as columns; the resource emits `null` for both until STA-008 retrofits the read-side subquery (ADR-0010 Option A).
- `DatastreamController` providing the six OGC CRUD endpoints — `index`, `show`, `store`, `update`, `replace`, `destroy` — plus the three nested-path actions `forThing`, `forSensor`, `forObservedProperty`.
- `StoreDatastreamRequest`, `UpdateDatastreamRequest`, `ReplaceDatastreamRequest` extending `StaFormRequest`. `unitOfMeasurement` is validated as a three-key Map (`name`/`symbol`/`definition` all required strings — partial maps rejected even on PATCH via `required_with:unitOfMeasurement`); `observationType` enum-locked via the new `ObservationTypes` registry; `observedArea` accepts the same GeoJSON enum lock + `GeoJsonCrsIs4326` rule as `Location.location`; `Thing@iot.id`, `Sensor@iot.id`, `ObservedProperty@iot.id` validated via the STA-004 `IotIdReference` rule (three adopters in one request — the rule's first multi-FK consumer).
- `DatastreamResource` / `DatastreamCollection` emitting the OGC PascalCase shape with `@iot.id`, `@iot.selfLink`, `unitOfMeasurement`, `observationType`, `observedArea`, `phenomenonTime` (null), `resultTime` (null), `properties`, plus four navigation links: `Thing@iot.navigationLink`, `Sensor@iot.navigationLink`, `ObservedProperty@iot.navigationLink`, `Observations@iot.navigationLink`. The Observations link target resolves to 404 until STA-008 — same forward-going pattern as the `Datastreams@iot.navigationLink` emission Sensors/ObservedProperties carried since STA-006/007 (now resolves).
- `ObservationTypes` registry under `src/Support/` — single source of truth for the five accepted `observationType` URIs (`OM_Measurement`, `OM_CategoryObservation`, `OM_CountObservation`, `OM_TruthObservation`, `OM_ComplexObservation`). Mirrors the `SensorEncodings` / `LocationEncodings` pattern locked by STA-003 / STA-006.
- `ConflictException` (STA-409) and ON DELETE RESTRICT integration on the three parent controllers — `ThingController`, `SensorController`, `ObservedPropertyController` — pre-check for dependent Datastreams and return STA-409 with `target` pointing at the parent path (e.g. `Things(7)`) when the FK would orphan a Datastream. OGC § 8.2.4 marks the parent FK relationships as mandatory; the package's RESTRICT policy enforces this at the storage layer.
- Migration: `2026_05_19_000600_create_datastreams_table` on `pgsql_sta` with `id`, `name` VARCHAR(255), `description` TEXT, `unit_of_measurement` JSONB, `observation_type` VARCHAR(512), `observed_area` `geometry(Geometry, 4326)` NULLABLE (added via raw DDL after the Schema::create call — same pattern as `locations.location`), `properties` JSONB DEFAULT '{}', `thing_id`/`sensor_id`/`observed_property_id` BIGINT FKs with `ON DELETE RESTRICT`. Composite indexes on `(thing_id, id)`, `(sensor_id, id)`, `(observed_property_id, id)` back the three nested-path queries. GIST index on `observed_area`. Reversible.
- Routes: `Route::staResource('Datastreams', ...)` and three `Route::staNavigation` calls — third adopter of the macro from ADR-0008 (`Things({id})/Datastreams`, `Sensors({id})/Datastreams`, `ObservedProperties({id})/Datastreams`).
- `Thing::datastreams()`, `Sensor::datastreams()`, `ObservedProperty::datastreams()` hasMany relations to back the nested paths and the FK-pre-check on parent destroy.
- Pest coverage: Datastreams CRUD (6 files — `Index`, `Show`, `Store`, `Update`, `Destroy`, `PropertiesShape`); FK-cascade coverage in `DestroyTest` for all three parent entities (STA-409 on parent delete with dependent Datastreams); `Things/NestedDatastreamsTest`, `Sensors/NestedDatastreamsTest`, `ObservedProperties/NestedDatastreamsTest` for the three nested paths; bidirectional route-name locks for all 6 entity-set routes plus the 3 new nested routes. Existing `Sensors/ShowTest` and `ObservedProperties/ShowTest` updated to assert the (now resolving) Datastreams nested-path returns an empty OGC collection envelope rather than 404.
- OpenAPI spec: `/Datastreams`, `/Datastreams({id})`, `/Things({id})/Datastreams`, `/Sensors({id})/Datastreams`, `/ObservedProperties({id})/Datastreams` paths plus `Datastream`, `DatastreamWrite`, `DatastreamCollection` and shared `UnitOfMeasurement` schemas. `Datastream` schema lists all emitted keys (including the null-by-default `phenomenonTime` / `resultTime` and `observedArea`) in `required` per the STA-006 forward-going pattern.
- ADR-0010 — Datastream derived time fields. Picks Option A (subquery on read) for `phenomenonTime` / `resultTime`. Rejected alternatives: Option B (denormalised cached columns with Observation triggers — write amplification + schema lying about derived state); Option C (continuous aggregate / mat-view — TimescaleDB coupling, freshness staleness, deferred until benchmarks demand it). STA-008 will replace the literal `null` emissions with the MIN/MAX subquery; STA-010 picker may revisit Option C if list-endpoint latency becomes a problem.
- Closes the carryover 404 on `Datastreams@iot.navigationLink` emitted by Things (STA-002), Sensors (STA-006) and ObservedProperties (STA-007).

### Added — STA-004 HistoricalLocation entity + Thing↔Location mutation trigger

- `HistoricalLocation` Eloquent entity bound to `pgsql_sta`, with explicit `$fillable` (`thing_id`, `time`), a `belongsTo(Thing)` relation and a `belongsToMany(Location)` snapshot through `historical_location_locations`. Per OGC § 8.2.3 the entity has **no** `properties` field; the resource omits one and a dedicated `PropertiesShape` test asserts its absence.
- `HistoricalLocationController` providing the six OGC CRUD endpoints — `index`, `show`, `store`, `update`, `replace`, `destroy` — plus the two nested-path actions `forThing` and `forLocation`.
- `StoreHistoricalLocationRequest`, `UpdateHistoricalLocationRequest`, `ReplaceHistoricalLocationRequest` extending `StaFormRequest`. `time` is required ISO 8601 (PATCH follows the STA-006/007 stricter pattern: `['sometimes', 'required', 'date']`); `Thing.@iot.id` is required + `exists:pgsql_sta.things,id`; optional `Locations[*].@iot.id` is validated against `pgsql_sta.locations,id`.
- `HistoricalLocationResource` / `HistoricalLocationCollection` emitting the OGC PascalCase shape with `@iot.id`, `@iot.selfLink`, `time`, `Thing@iot.navigationLink`, `Locations@iot.navigationLink`.
- `HistoricalLocationRecorder` service — the **single** chokepoint for inserting `historical_locations` rows. Idempotency rule per ADR-0009: trigger time is truncated to whole seconds, so any number of pivot mutations within the same `(thing_id, second)` window collapse into one HistoricalLocation row; the snapshot's Locations pivot is updated via `syncWithoutDetaching` to remain additive.
- **Auto-trigger** — `ThingLocationPivot` (custom Eloquent Pivot) + `ThingLocationPivotObserver` listen to `created` / `deleted` events on the `thing_locations` table. Any `Thing::locations()->attach($id)`, `detach($id)` or `sync([...])` call automatically delegates to the recorder, closing the loop on the existing `HistoricalLocations@iot.navigationLink` 404 emitted since STA-002 / STA-003. `Thing::locations()` and `Location::things()` now declare `->using(ThingLocationPivot::class)`.
- Migrations: `2026_05_18_000300_create_historical_locations_table` (`id`, `thing_id` FK ON DELETE CASCADE, `time` TIMESTAMPTZ, timestamps, composite index on `(thing_id, time)`) and `2026_05_18_000301_create_historical_location_locations_table` (pivot with composite PK + cascading FKs). Both reversible.
- Routes: `Route::staResource('HistoricalLocations', ...)` and two `Route::staNavigation` calls — second adopter of the macro from ADR-0008.
- Pest coverage: HistoricalLocations CRUD (6 files — `Index`, `Show`, `Store`, `Update`, `Destroy`, `PropertiesShape`); `AutoTriggerTest` covering attach / detach / sync semantics plus the idempotency rule; bidirectional route-name locks for all 6 entity-set routes plus the 2 new nested routes; `Things\NestedHistoricalLocationsTest` and `Locations\NestedHistoricalLocationsTest` for the nested paths.
- OpenAPI spec: `/HistoricalLocations`, `/HistoricalLocations({id})`, `/Things({id})/HistoricalLocations`, `/Locations({id})/HistoricalLocations` paths plus `HistoricalLocation`, `HistoricalLocationWrite`, `HistoricalLocationCollection` schemas — no `properties` field on either schema per OGC § 8.2.3.
- ADR-0009 — Pattern lock for the mutation trigger (custom Pivot + observer + recorder service); rejected alternatives (controller-only invocation, raw PL/pgSQL trigger) documented.
- Closes the carryover 404 on `HistoricalLocations@iot.navigationLink` emitted by Things (STA-002) and Locations (STA-003).

### Added — STA-007 ObservedProperty entity

- `ObservedProperty` Eloquent entity bound to `pgsql_sta`, with explicit `$fillable` and the shared `JsonObject` cast on `properties` (ADR-0006).
- `ObservedPropertyController` providing the six OGC CRUD endpoints — `index`, `show`, `store`, `update`, `replace`, `destroy`. No nested-path actions (ObservedProperty is standalone; Datastream (STA-005) carries the inverse FK).
- `StoreObservedPropertyRequest`, `UpdateObservedPropertyRequest`, `ReplaceObservedPropertyRequest` extending `StaFormRequest`; `definition` is validated as an http/https URL per OGC § 8.2.6 (vocabulary resolution is out of scope), `description` follows STA-006's stricter PATCH pattern (`['sometimes', 'required', 'string']`).
- `ObservedPropertyResource` / `ObservedPropertyCollection` emitting the OGC PascalCase shape with `@iot.id`, `@iot.selfLink`, `Datastreams@iot.navigationLink`. The Datastreams link target resolves to 404 until STA-005 lands the entity, per OGC § 8.2.6 navigation properties.
- Migration: `observed_properties` table on `pgsql_sta` with `name`, `definition` (VARCHAR 2048 for long vocabulary URLs), `description` and `properties` (JSONB DEFAULT '{}') columns. Reversible.
- Route: `Route::staResource('ObservedProperties', ObservedPropertyController::class)` — six OGC routes under the existing `sensorthings.` group prefix.
- Pest coverage: ObservedProperties CRUD (6 files — `Index`, `Show`, `Store`, `Update`, `Destroy`, `PropertiesShape`); bidirectional ObservedProperties route-registration locks; raw-body assertion on the OGC Map shape for `properties` per ADR-0006.
- OpenAPI spec: `/ObservedProperties`, `/ObservedProperties({id})` paths plus `ObservedProperty`, `ObservedPropertyWrite`, `ObservedPropertyCollection` schemas with `description` and `properties` in the `required` list (forward-going pattern from STA-006).

### Deferred (intentional)

- Datastream entity + FK from Datastream to ObservedProperty — STA-005 (link emitted on ObservedProperty response per OGC § 8.2.6; target endpoint returns 404 today).
- Vocabulary URI resolution / validation of `definition` content — out of v1.
- Linked-data alignment with QUDT / UCUM — out of v1.

### Added — STA-006 Sensor entity

- `Sensor` Eloquent entity bound to `pgsql_sta`, with explicit `$fillable` and the shared `JsonObject` cast on `properties` (ADR-0006).
- `SensorController` providing the six OGC CRUD endpoints — `index`, `show`, `store`, `update`, `replace`, `destroy`. No nested-path actions (Sensor is standalone; Datastream (STA-005) carries the inverse FK).
- `StoreSensorRequest`, `UpdateSensorRequest`, `ReplaceSensorRequest` extending `StaFormRequest`; `encodingType` is enum-locked via the new `SensorEncodings` registry (`application/pdf`, `text/html`, `application/json`, `text/xml`) — the same pattern as `LocationEncodings` from STA-003.
- `SensorResource` / `SensorCollection` emitting the OGC PascalCase shape with `@iot.id`, `@iot.selfLink`, `Datastreams@iot.navigationLink`. The Datastreams link target resolves to 404 until STA-005 lands the entity, per OGC § 8.2.5 navigation properties.
- `SensorEncodings` registry — single source of truth for the supported `encodingType` values.
- Migration: `sensors` table on `pgsql_sta` with `name`, `description`, `encoding_type`, `metadata` (TEXT) and `properties` (JSONB DEFAULT '{}') columns. Reversible.
- Route: `Route::staResource('Sensors', SensorController::class)` — six OGC routes under the existing `sensorthings.` group prefix.
- Pest coverage: Sensors CRUD (6 files — `Index`, `Show`, `Store`, `Update`, `Destroy`, `PropertiesShape`); bidirectional Sensors route-registration locks; raw-body assertion on the OGC Map shape for `properties` per ADR-0006.
- OpenAPI spec: `/Sensors`, `/Sensors({id})` paths plus `Sensor`, `SensorWrite`, `SensorCollection` schemas with `description` and `properties` in the `required` list.

### Deferred (intentional)

- Datastream entity + FK from Datastream to Sensor — STA-005 (link emitted on Sensor response per OGC § 8.2.5; target endpoint returns 404 today).
- SensorML parsing / validation of `metadata` content — out of v1.
- Versioning of Sensor metadata — Could-Have.

### Added — STA-003 Location entity

- `Location` Eloquent entity bound to `pgsql_sta`, with explicit `$fillable`, `JsonObject` cast on `properties` and the new `PostGisGeometry` cast on `location`.
- `LocationController` providing the six OGC CRUD endpoints plus the nested-path `forThing` action.
- `StoreLocationRequest`, `UpdateLocationRequest`, `ReplaceLocationRequest` with structural GeoJSON validation; `LocationEncodings` registry for `encodingType` extensibility.
- `LocationResource` / `LocationCollection` emitting the OGC PascalCase shape with `@iot.id`, `@iot.selfLink`, `Things@iot.navigationLink`, `HistoricalLocations@iot.navigationLink`.
- Migrations: `locations` table on `pgsql_sta` with `geometry(Geometry, 4326)` column and `locations_location_gix` GIST index; `thing_locations` many-to-many pivot with ON DELETE CASCADE on both sides.
- `Thing::locations()` belongsToMany relation; nested route `GET /v1.1/Things({id})/Locations` registered via the new `Route::staNavigation` macro.
- `Route::staNavigation` macro extending `RouteMacros` (idempotent, integer-only ids, bare-name composition with the group's `sensorthings.` prefix).
- `PostGisGeometry` cast bridging PostGIS binary geometry and GeoJSON via `ST_AsGeoJSON` / `ST_GeomFromGeoJSON`, with SRID-4326 guard at the cast layer.
- Pest coverage: Locations CRUD (5 files), geometry round-trip (Point/Polygon/MultiPolygon + GIST index assertion), nested `Things({id})/Locations` (parent-404 + named-route resolution), `PostGisGeometry` unit tests, bidirectional Locations route-registration locks.
- ADR-0007 (PostGIS↔GeoJSON cast) and ADR-0008 (`Route::staNavigation` macro contract + adoption checklist for STA-005..STA-009).
- OpenAPI spec: `/Locations`, `/Locations({id})`, `/Things({id})/Locations` paths plus `Location`, `LocationWrite`, `LocationCollection`, `GeoJsonGeometry` schemas.

### Deferred (intentional)

- HistoricalLocation entity + mutation trigger — STA-004 (link emitted on Location response per OGC § 8.2.2; target endpoint returns 404 today).
- Spatial `$filter` operators (`geo.intersects`, `geo.distance`) — STA-010 + Would-Have.
- Additional `encodingType`s beyond `application/geo+json` — extension point only.

### Added — STA-001 bootstrap

- Package skeleton: `composer.json`, namespace `Collaborall\TestbedSensordataServer\`, Laravel 12 service provider auto-discovery.
- `SensorThingsServiceProvider` registers config, migrations, routes, and the `sta:install` / `sta:conformance` artisan commands.
- `config/sensorthings.php` with every key documented in `MODULE-LAYOUT.md`.
- Stub `GET /v1.1/` capabilities controller returning the eight OGC entity sets in PascalCase plus conformance class IRIs.
- OGC error envelope wired through `StaExceptionRenderer`.
- `ExtensionGuard` boot-time check that the configured Postgres connection has `timescaledb` and `postgis`.
- Placeholder migration `2026_05_18_000000_verify_sensorthings_extensions.php` that asserts extensions are present on `pgsql_sta`.
- `docker-compose.yml` pinning `timescale/timescaledb-ha:pg16.4-ts2.17.1-all` for local dev/test.
- Pest test suite with Orchestra Testbench, real-Postgres feature tests for the capabilities endpoint and the extension guard, and a unit test for the OGC error envelope.
- GitHub Actions CI: Pint, PHPStan (level max), Rector (dry run), Pest with Postgres+TimescaleDB+PostGIS service, composer audit.
- ADRs 0001 (license), 0002 (package vs in-tree module), 0003 (Postgres+Timescale+PostGIS).
- ant-backend integration artefacts staged under `docs/integration/ant-backend/` for copy-paste once the host repo is available.
- README covering install, configuration, tests, conformance, license.

### Deferred (intentional)

- All eight OGC entities — STA-002..STA-009
- OData parser — STA-010
- Observation hypertable schema and ObservationStore — STA-011
- OpenAPI generator command — STA-012 (stub `docs/openapi.yaml` only)
- `sta:conformance` runner — STA-013 (command reserved, prints notice)
