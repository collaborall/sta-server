# ADR-0022 — Observation aggregation endpoint

Status: Accepted
Date: 2026-06-17
Ticket: STA-052

## Context

Charting portals (the sta-portal "Observations browser") need to render a
time window that can hold far more observations than a chart — or a browser
heap — can usefully show. The raw `GET /v1.1/Observations` collection caps a
response at `pagination.max_top` (10k) and orders by `id`, so a naive client
fetch over a busy window returns the *oldest* N rows clustered at the start of
the window rather than a representative shape across it.

The professional pattern is server-side downsampling: bucket the window into
fixed-width intervals and return a per-bucket aggregate (avg/min/max/count).
The backend already runs on TimescaleDB (ADR-0003, ADR-0011) whose
`time_bucket()` is built for exactly this and is already used by the stats
endpoint (ADR-0020).

This ADR records four decisions about how to expose it.

## Decision

### 1. It is a management extension, not an OGC route

Aggregation is **not** part of the OGC SensorThings API Part 1 conformance
classes. The spec (15-078r6 / 18-088) follows OData but mandates only
`$filter`/`$orderby`/`$top`/`$skip`/`$count`/`$select`/`$expand`; it never
defines server-side `$apply`/`groupby`. The only OGC extension, STAplus
(22-022r1), covers ownership/licensing, not aggregation.

We therefore expose it at `GET /v1.1/observations/aggregate` (lowercase, a
deliberate contrast with the OGC `Observations(...)` parentheses grammar),
registered beside `/stats` and `/health` as a portal-facing management
endpoint rather than on the `Observations` entity set.

Rationale:

- Putting non-spec query behaviour on the OGC entity set would pollute the
  surface the `sta:conformance` runner (ADR-0016) diffs against FROST.
- It inherits the host's `sta.read` gate exactly like `/stats` — bucketed
  values are still observation data — and is NOT on the StaGate
  `BYPASS_ROUTES` list.
- The OpenAPI introspector lists it under `MANAGEMENT_OPERATIONS`
  (200 `ObservationAggregate` + 400 `Error`) so the generated spec stays in
  sync with the route table without inventing an entity schema.

### 2. Interval is derived from a target bucket count, snapped to a ladder

The caller passes a target `buckets` count (default
`aggregate.default_buckets` = 500) and the server derives the width from
`(until − since) / buckets`, snapped UP to the nearest clock-friendly ladder
step (1s, 5s, 10s, 15s, 30s, 1m, 2m, 5m, 10m, 15m, 30m, 1h, 2h, 3h, 6h, 12h,
1d, 1w, 30d). An explicit `interval` (seconds) overrides the derivation.

Rationale:

- This is the Grafana `$__interval` model: fixing the *number of points*
  (≈ chart width) rather than the width keeps every preset (1h / 24h / 7d /
  30d) at a constant, hanteerbaar point count regardless of data density.
- Snapping to a ladder lands bucket edges on round clock boundaries, which
  reads better on a time axis than arbitrary 7.2s-wide buckets.
- Keeping the derivation server-side means the client stays dumb: it sends
  the window and a target, and reads back `interval_seconds`.

### 3. Hard bucket ceiling, no gap-filling

An explicit `interval` that would produce more than `aggregate.max_buckets`
(default 5000) buckets is rejected with `STA-400`. Derived intervals clamp
the target to the same ceiling. Empty buckets are omitted from the response
(no `time_bucket_gapfill`).

Rationale:

- The ceiling is the backstop that stops a single request fanning a
  multi-year window at 1s resolution into millions of grouped rows.
- Gap-filling would inflate fine-grained responses with mostly-empty rows;
  line charts connect across gaps anyway. Revisit if a consumer needs
  explicit nulls (e.g. to break the line on missing data).

### 4. Numeric-only aggregation

`result` is stored uncast as JSONB (ADR-0011, decision #4) because OMS allows
vector/string/complex results. The aggregation filters
`jsonb_typeof(result) = 'number'` and casts `(result #>> '{}')::numeric`, so
non-numeric streams return an empty bucket list rather than a cast error.

Rationale:

- avg/min/max are only meaningful for scalars; silently skipping non-numeric
  rows is safer than 500-ing on a mixed stream.
- A future ticket can add a `stat=last` mode for non-numeric streams if the
  testbed surfaces a need.

## Consequences

### Positive

- The portal can render any preset over the full window with a bounded point
  count; the database does the downsampling on the existing composite index.
- The conformance surface stays clean — no non-OGC query option leaks onto
  the entity routes.

### Negative

- Aggregation is a vendor extension: clients that only speak strict OGC will
  not discover it via the capabilities document.
- Numeric-only means mixed/non-numeric streams aggregate to empty until a
  `stat` mode is added.

### Mitigations

- The endpoint is documented in `management-api-spec.md` §10 and the OpenAPI
  spec so portal authors find it.
- `interval_seconds` + `bucket_count` are echoed in the response so the
  client can label the axis and never has to re-derive the server's choice.

## References

- `docs/management-api-spec.md` §10 — Observation aggregation endpoint spec
- ADR-0011 — TimescaleDB hypertable design (uncast JSONB `result`)
- ADR-0020 — Stats endpoint (sibling management endpoint; first `time_bucket` use)
- ADR-0016 / ADR-0018 — conformance runner + HTTP layer (the surface kept clean)
- OGC 15-078r6 / 18-088 — SensorThings API Part 1 (mandated query options)
- OGC 22-022r1 — STAplus (the only official extension; not aggregation)
- TimescaleDB docs — `time_bucket()`
