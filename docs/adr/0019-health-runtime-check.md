# ADR-0019 — Health endpoint runtime check semantics

Status: Accepted
Date: 2026-05-21
Ticket: STA-041

## Context

Management portals registering this server (see `docs/management-api-spec.md`)
need a self-describing probe that answers a simple operator question: is
this STA server reachable *and* able to serve requests right now? Hitting
a real entity collection works as a smoke test but conflates four
distinct failure modes — DB unreachable, extension dropped, schema
drift, application bug — into one HTTP status code. The portal cannot
tell from a `500` whether to suggest "check Postgres" or "run
migrations" to the operator.

The spec at `docs/management-api-spec.md` §1 mandates `GET /v1.1/health`
returning a structured body whose `checks` map names the failing
subsystem. This ADR records the runtime-check semantics: which checks
run, how they relate to the boot-time `ExtensionGuard`, why the route
sits outside the `sta.read` gate, and how the four checks are bounded
in time.

## Decision

The health endpoint runs four read-only checks against the configured
`pgsql_sta` connection and returns 200 when all pass, 503 when any
fail. The four checks are deliberately limited to states an operator
can correct in under five minutes:

1. **`database`** — `SELECT 1`. Bounded by Postgres' session-level
   `statement_timeout = 2000`. Result one of `ok` / `timeout` /
   `unreachable`.
2. **`timescaledb_extension`** — `pg_extension` lookup. Result `ok`
   or `missing`.
3. **`postgis_extension`** — same shape. Result `ok` or `missing`.
4. **`migrations`** — diff of the package's on-disk migration filenames
   against the `migrations` table. Result `ok` or `pending: <name>`.

Each check has a corresponding error string appended to the top-level
`errors` array when it fails; the portal renders the array to the
operator verbatim.

### Boot-time check vs runtime check (the load-bearing distinction)

The package's `ExtensionGuard` runs once at boot and refuses to
register routes when `timescaledb` or `postgis` is missing (RULES.md
R3.2). That guard is **authoritative** — boot fails hard, the
operator gets an actionable error on the first request, and there is
no ambiguity about whether the server is usable.

So why re-check at runtime in `/v1.1/health`?

Because extensions can be dropped *after* boot. An operator running
`DROP EXTENSION timescaledb CASCADE` from a psql shell against a
running server leaves every existing PDO connection still believing
the extension is present. The boot guard is a one-shot check, not a
heartbeat. A portal that registered the server pre-drop would still
believe the server is healthy until the next request that actually
hits a hypertable — at which point the user sees an opaque 500.

The runtime check inside `/v1.1/health` closes that gap. The portal
sees `503 degraded` with `timescaledb_extension: missing` and can
notify the operator before a real client request fails. The two
checks are therefore complementary, not redundant: boot is fast-fail
on misconfigured deployments, runtime is the portal's heartbeat.

### Why health bypasses `sta.read`

The integration's `StaGate` middleware enforces `sta.read` on every
GET request. Health is an exception: a portal needs to probe a
server before any STA access has been granted to its calling user.
The capability list ("what can this server serve?") and the
operational state ("can it serve right now?") are conceptually
separate from the entity-level read ability the gate enforces.

The route name `sensorthings.health` is added to `StaGate`'s
`BYPASS_ROUTES` constant. The host's `auth_middleware` group entry
still applies — unauthenticated callers do not reach the route
unless the host explicitly mounts it outside its auth group. This
matches spec §1.1's "Decide before STA-1 starts" question: we keep
the route inside `auth_middleware` and document the host
composition choice for unauthenticated mode.

### Why migrations is a file-vs-table diff (not `migrate:status`)

`php artisan migrate:status` boots the framework's migration
repository, instantiates every migration class, and prints a table.
Inside a request-handler that runs on every health probe, that
overhead would push the response well past the 100ms typical /
500ms p99 budget in spec §1.4. The repository instantiation is
also brittle when migrations have side-effects on construction
(rare but possible).

The check we actually run reads `migrations.migration` rows from
the `pgsql_sta` connection and diffs against `basename(*.php)`
inside `database/migrations/`. The same diff `migrate:status`
performs, minus the framework boot cost. Coverage is identical
for the question the portal cares about: "is the schema up to
date with the package version that's installed?"

If a migration file is present but the table row is missing, the
schema is behind. If a migration row is present but the file is
gone, the schema is ahead of the code (probably a downgrade) — we
do not flag this because spec §1.3 only asks about *pending*
migrations.

### Why `statement_timeout` (not `PDO::ATTR_TIMEOUT`)

`PDO::ATTR_TIMEOUT` is honoured per driver. For `pdo_pgsql` it
affects connect-time behaviour but not statement execution time —
a SELECT that runs for hours against an established connection
will not be cancelled. The Postgres-native bound is
`statement_timeout`, settable per session. We `SET statement_timeout
= 2000` immediately before `SELECT 1`, then restore `= 0` in a
`finally` block so the pooled connection does not leak the bound
to unrelated queries.

For the unreachable-host case (the connection itself fails to
establish), the OS-level TCP timeout governs the latency; on
localhost the typical refused-connection round-trip is well
under 50ms, which keeps the overall response inside the 2s spec
budget for the connect-failure path. PDO's connect timeout
configuration via the DSN (`connect_timeout=2`) would tighten this
further but is not exposed by Laravel's pgsql driver config; we
accept the OS default because the typical refused-port latency
already meets the spec target.

## Consequences

- The health endpoint is genuinely useful as a portal heartbeat —
  it can distinguish four root causes the portal would otherwise
  conflate into "server unhealthy".
- The boot-time guard's hard-fail behaviour is unchanged; this
  endpoint is additive.
- The route name `sensorthings.health` is now part of the package
  contract. Renaming it would require a coordinated change in
  every integration's `StaGate` bypass list.
- A future addition for management endpoints (stats, conformance
  HTTP — STA-042, STA-043) extends the same `BYPASS_ROUTES` list
  if they need to skip the read gate. Stats explicitly stays
  inside `sta.read` per the spec, so the list stays small.
- The OpenAPI generator's `RouteIntrospector` learns a third
  category of routes (entity, capabilities, management) with
  bespoke response schemas (`Health`, `HealthDegraded`). The
  generator emits the path; the schemas are handwritten in
  `docs/openapi.yaml` and preserved by `SpecMerger` because the
  generator's `SchemaBuilder` only emits OGC entity schemas.

## Alternatives considered

1. **Run health behind `sta.read`** — rejected. Portals need to
   probe pre-auth-context per spec §1.1.
2. **Drop the runtime extension check; trust boot** — rejected.
   Operator-side `DROP EXTENSION` post-boot is plausible and the
   resulting 500s would be opaque to the portal.
3. **Use `php artisan migrate:status` internally** — rejected,
   too slow per the 100ms typical budget.
4. **Add a `connect_timeout` field to `config/sensorthings.php`
   and rewire the pgsql driver config** — rejected for STA-041,
   left as a future refinement. The OS TCP timeout on localhost
   already keeps refused-port latency well under the 2s bound.

## References

- `docs/management-api-spec.md` §1
- ADR-0008 — nested-path routing macro (precedent for keeping
  routes per OGC contract distinct from package-internal additions)
- `src/Support/ExtensionGuard.php` — the boot-time check this
  endpoint complements
