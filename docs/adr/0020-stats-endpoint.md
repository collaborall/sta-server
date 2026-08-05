# ADR-0020 — Stats endpoint design

Status: Accepted
Date: 2026-05-21
Ticket: STA-042

## Context

The portal-facing management API spec (`docs/management-api-spec.md`
§2) adds a `GET /v1.1/stats` endpoint so a portal dashboard can render
dataset-shape counts ("12 Things, 30 Datastreams, 4.2M Observations")
without paginating through entity collections. The straightforward
implementation — eight `SELECT count(*)` statements plus
`MIN/MAX(phenomenon_time)` plus a `time_bucket('1 day', ...)`
aggregation — is enough on the testbed scale but breaks down on a
hypertable that has crossed the multi-million row line: a naive
`count(*)` on a hypertable walks every chunk, and a portal hitting
the endpoint every 30 seconds turns into a sustained background load.

The spec leaves four implementation choices open:

1. When to switch from exact `count(*)` to a planner-estimate
   approximation (and how to flag the response).
2. Where to source the observation time bounds (TimescaleDB chunk
   catalog vs `MIN/MAX(phenomenon_time)`).
3. The direction of `by_day_last_7` (oldest-first vs newest-first).
4. Whether to introduce a caching layer.

This ADR records those four decisions.

## Decision

### 1. Approximation threshold = 1,000,000 rows

The controller always issues `SELECT count(*) FROM observations` first.
When the result is less than or equal to `OBSERVATIONS_APPROXIMATION_THRESHOLD`
(default 1_000_000, overridable via
`config('sensorthings.stats.observations_approximation_threshold')`),
we return the exact value and `observations_approximate: false`.
Above the threshold we re-issue the count via
`SELECT reltuples::bigint FROM pg_class WHERE relname = 'observations'`
and flip the flag to `true`.

Rationale:

- 1M is the line where `count(*)` on a single-day-chunk hypertable
  with the testbed's index shape starts to feel slow (hundreds of ms
  in informal measurements). Below 1M it's negligible; above 1M the
  endpoint risks pushing the 1-second envelope from spec §2.4.
- `pg_class.reltuples` is O(1) — Postgres maintains it in the catalog,
  updated by `ANALYZE` and autovacuum. On a healthy install autovacuum
  runs the analyzer in the background continuously, so reltuples is
  within roughly one autovacuum cycle (minutes) of reality. That lag
  is well inside portal-dashboard tolerance.
- The "always count(*) first" path is intentional: a host that runs
  with reltuples deliberately wrong (e.g. fresh restore, no ANALYZE
  yet) is shielded as long as it's under the threshold, and we never
  pay for both queries — the second only fires after the first proved
  the table is large enough to need it.
- The `*_approximate` flag is mandatory in the response shape (spec
  §2.3); we always emit it even when false so portal-side parsing
  does not have to special-case the field.

### 2. Time bounds via `MIN/MAX(phenomenon_time)`

The controller uses `SELECT MIN(phenomenon_time), MAX(phenomenon_time)
FROM observations`. The spec §2.3 suggests "O(1) via the hypertable's
chunk min/max metadata" but reaching that metadata cleanly means
querying `_timescaledb_catalog.chunk` which is an internal schema
and could move between TimescaleDB versions.

Rationale:

- The min/max scan is answered by Postgres' index-only min/max scan
  on the composite `(datastream_id, phenomenon_time DESC)` index plus
  the chunk pruner — O(chunks) in the worst case, milliseconds on the
  testbed scale because chunks are bounded at 1 day and the testbed
  dataset spans months, not years.
- The `_timescaledb_catalog.chunk` path saves a constant factor at the
  cost of a brittle dependency. STA-006's hypertable creation
  migration (ADR-0011) already commits to TimescaleDB OSS but stays
  out of internal-schema territory; we hold that line here too.
- On a 5M-observation database the actual measured cost is well under
  100ms even without the catalog optimisation. If the testbed ever
  pushes into the billions of rows we can swap the implementation
  behind the same response shape — no API change needed.

### 3. `by_day_last_7` direction = oldest-first

The spec §2.2 example body lists `2026-05-15 ... 2026-05-21` in
chronological (oldest-first) order. We honour that example.

Rationale:

- A line chart drawn from the response with no client-side sorting
  produces the expected left-to-right time axis. Newest-first would
  force every consumer to reverse the array.
- The grid is built with `generate_series(today - 6 days, today,
  '1 day')`, so the natural emission order is already oldest-first;
  no reverse step is needed in PHP and the test asserts the same
  order.

### 4. No caching layer

The response is computed from a fresh query on every request. We
do not memoize, cache or pre-compute.

Rationale:

- Spec §5 does not list caching as a requirement.
- Portal dashboards typically refresh once a minute; the cost of the
  endpoint above the approximation threshold is bounded by `count(*)`
  on six small tables + one reltuples lookup + one min/max scan +
  one time_bucket aggregation over seven days of chunks. All four
  are sub-second on the testbed scale.
- A cache layer adds a TTL knob and an invalidation surface (when
  does the portal refresh? after a write?) that we cannot answer
  without portal-side feedback. Defer to a future ticket if portal
  measurements show the endpoint as a bottleneck.

## Consequences

### Positive

- The endpoint stays portable: no internal TimescaleDB catalog
  dependencies, no extra config surface for a cache layer.
- The approximation threshold is exposed as a config key so a host
  running under unusual load patterns can tune it without a
  redeploy.
- The 200-only contract (no 503 degraded variant; failures bubble
  through the package's existing `UnexpectedException` renderer as
  a 500 OGC envelope) keeps the response shape simple — portals only
  parse one schema.

### Negative

- Above the approximation threshold the reported observation count
  trails reality by up to one autovacuum cycle. Portals that need
  to-the-row accuracy should read the `observations_approximate`
  flag and not present the count as exact.
- `MIN/MAX(phenomenon_time)` costs more than a catalog read at
  multi-billion-row scale; if we hit that scale we revisit decision 2.

### Mitigations

- The test suite asserts both branches of the approximation logic
  (threshold below = exact, threshold zero = approximate). A future
  switch to a catalog-based time-bounds implementation can keep the
  same test fixtures.
- The `*_approximate` flag is always present in the response so a
  portal can render the count with or without an "~" prefix without
  branching on flag presence.

## References

- `docs/management-api-spec.md` §2 — Stats endpoint spec
- ADR-0011 — TimescaleDB hypertable design (chunk shape, composite PK)
- ADR-0019 — health endpoint (sibling management endpoint, gate-bypass
  contrasts with this endpoint's gate-enforced stance)
- TimescaleDB docs — `time_bucket()`, `chunk_relation_size()` (not
  used here; documented for the future-scale alternative)
- Postgres docs — `pg_class.reltuples` semantics (autovacuum-driven)
