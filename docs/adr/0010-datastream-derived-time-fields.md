# 10 — Datastream `phenomenonTime` and `resultTime` derivation strategy

- Status: accepted
- Date: 2026-05-19
- Deciders: Collaborall (STA-005)

## Context

OGC 15-078r6 § 8.2.4 defines Datastream's `phenomenonTime` and `resultTime`
as **derived** TimeInterval values: each spans the earliest-to-latest of
the Observations belonging to the Datastream. They are emission-only
fields on the OGC wire format — clients cannot PATCH/PUT them, the server
materialises them on read.

STA-005 lands the `Datastream` entity but the `Observations` table does
not exist yet (it lands in STA-008 with TimescaleDB hypertable semantics).
For every Datastream in STA-005 the derived intervals are unambiguously
`null`. The ADR is required now anyway because the read-path shape of
`Datastream` locks the storage-side trade-off for STA-008: once a client
starts depending on the chosen derivation strategy, switching strategies
is observable on the wire (cache freshness, write latency, schema shape).

This ADR pins how the derivation is computed.

## Alternatives considered

### Option A — Subquery on every read (chosen)

Compute `phenomenonTime` and `resultTime` at resource-emission time:

```sql
SELECT
    tstzrange(MIN(phenomenon_time), MAX(phenomenon_time), '[]') AS phenomenon_time,
    tstzrange(MIN(result_time),     MAX(result_time),     '[]') AS result_time
FROM observations
WHERE datastream_id = ?
```

For STA-005 the Observations table doesn't exist; the resource emits
`null` for both fields without issuing the subquery. STA-008 retrofits
the subquery via a dedicated query method on `DatastreamResource` (or a
small read-side service) that runs once per resource emission.

**Pros**
- No denormalised state — the Observations rows are the single source of
  truth, no cache invalidation problem.
- The migration in STA-005 carries no derived columns, so the schema does
  not lie about what is and isn't stored.
- Aligns with how OGC § 8.2.4 describes the fields ("derived from the
  Datastream's Observations") — the storage shape matches the spec shape.
- Trivial to implement and to reason about; correct by construction.
- STA-008's hypertable index `(datastream_id, phenomenon_time)` makes the
  MIN/MAX pair an index-only scan on TimescaleDB — well-optimised for
  the dominant access pattern.

**Cons**
- Two extra queries per Datastream resource emission once Observations
  exist (one for `phenomenonTime`, one for `resultTime`, or one joined
  query). On `index` of N Datastreams this becomes N (or N×2) extra
  queries unless we batch via a JOIN/GROUP-BY against `observations`.
- The `N+1` flavour is a real risk at list endpoints with high
  `$top` and dense Observation data. The mitigation lives in STA-008 (a
  batched aggregate join in `DatastreamCollection`), not in STA-005.

### Option B — Denormalised cached columns updated by Observation triggers

Add nullable `phenomenon_time tstzrange` and `result_time tstzrange`
columns to the `datastreams` table. An Observation `created` / `updated`
/ `deleted` Eloquent observer (or a Postgres `AFTER INSERT/UPDATE/DELETE`
trigger) recomputes the affected Datastream's range and writes it back.

**Pros**
- O(1) read regardless of Observations count.
- Read-side code is trivial (`return $datastream->phenomenon_time`).

**Cons**
- Cache invalidation on every Observation insert/update/delete. With
  TimescaleDB hypertable inserts running into thousands per second on
  the testbed's ingestion path, recomputing on every insert is a real
  write-amplification cost.
- The trigger has to MIN/MAX the entire Observation history per insert,
  or maintain a separate sliding-window state — either is a non-trivial
  storage-layer service that ADR-0009-style pivot-observer logic already
  taught us is fiddly.
- The schema lies: `phenomenon_time` exists as a column on
  `datastreams` even though the entity does not own that data — it's a
  derived projection. Future developers will ask "can I PATCH it?" and
  the answer is no, but the schema says yes.
- Inconsistency window: between an Observation insert and the trigger
  firing the Datastream's column is stale. Tolerable in steady state but
  surprises any "POST Observation → GET Datastream immediately" test.

### Option C — Materialised view or Postgres generated column

A Postgres materialised view aggregating Observations per Datastream,
refreshed on a schedule (`REFRESH MATERIALIZED VIEW CONCURRENTLY ...`)
or as a continuous aggregate on the TimescaleDB hypertable.

**Pros**
- Read is a single indexed scan on the view.
- TimescaleDB continuous aggregates auto-refresh on a configurable
  schedule, so the cache-invalidation cost is amortised against the
  refresh interval rather than every Observation insert.

**Cons**
- Couples the package to TimescaleDB-specific features (continuous
  aggregates are not vanilla Postgres). RULES.md R3 requires
  TimescaleDB but Option B/C both stretch that coupling deeper into
  read-side code paths. Vanilla Postgres mat-views need a separate
  refresh strategy that is not free.
- Refresh staleness is observable: a Datastream's `phenomenonTime` will
  trail the latest Observation by up to one refresh interval. The OGC
  spec does not pin a freshness guarantee but conformance suites and
  ingestion-loop integration tests are likely to assert "POST
  Observation, then immediately GET Datastream, see updated range".
- Most complex of the three to implement, test, and document.

## Decision

Adopt **Option A — subquery on read**:

- The `datastreams` migration in STA-005 carries **no** `phenomenon_time`
  / `result_time` columns. The schema matches the spec semantics
  (derived, not stored).
- `DatastreamResource::toArray()` emits `phenomenonTime` and `resultTime`
  as `null` for STA-005. STA-008's epic will replace the `null` literals
  with a derivation method that runs the MIN/MAX subquery against
  `observations`.
- For collection endpoints, STA-008 will batch the aggregate by joining
  the subquery against the paged Datastream set; STA-005's
  `DatastreamCollection` simply emits `null` for every row.

The trade-off: STA-005 ships fast and clean; STA-008 carries a small
follow-on to wire the derivation. The follow-on is intrinsic — we cannot
emit derived intervals before there are Observations to derive from.

### Why not Option B even though writes are likely slower

In testbed ingestion the Observation insert rate exceeds the Datastream
read rate by orders of magnitude. Pushing aggregate maintenance onto
every insert is the wrong direction; reads can absorb the cost.

### Why not Option C even with TimescaleDB

A continuous aggregate is the right answer **if** read perf becomes a
production problem. It is not yet. ADR-0010 leaves the door open:
STA-008 picker may revisit if benchmarks during STA-010 (`$filter` /
`$expand`) show the read-path subquery materially hurts list latency.
The revisit cost is contained — `DatastreamResource` is the single
chokepoint for derivation and can swap to a continuous-aggregate view
without changing the wire format.

## Test obligation

STA-005:
- `tests/Feature/Datastreams/ShowTest.php` asserts `phenomenonTime` and
  `resultTime` are both `null` on a freshly-created Datastream.
- `tests/Feature/Datastreams/IndexTest.php` asserts the same on the
  list-endpoint envelope.

STA-008 (forward obligation):
- Replace the `null` emission with the subquery-derived range.
- Add Pest coverage for "POST Observation → GET Datastream sees range".
- Add a benchmark test for `index` with N Datastreams × M Observations
  to track the cost of the read-path subquery.

## Consequences

Positive:

- The schema does not carry derived state, which keeps the package's
  data model honest.
- No cache-invalidation logic in STA-005 means no risk of stale ranges
  surfacing through edge cases (transaction boundaries, async observers).
- Switching to Option C later is a single-file change in
  `DatastreamResource`; the migration does not lock the choice.

Negative:

- STA-008 carries the derivation cost; STA-005's `null` emission is a
  honest placeholder, not a final shape. Tests on `null` may need to be
  amended (or expressed as "either null or a range") at STA-008 time.
- List endpoints with high `$top` will run N (or N×2) aggregate queries
  unless STA-008 batches. The batching is mandatory for STA-010
  performance — flagged as a known cost up front.

## References

- OGC 15-078r6 § 8.2.4 — Datastream entity (derived time fields).
- ADR-0006 — JSON Map shape (the same "don't lie about the schema"
  principle as keeping derived state out of the table).
- STA-005 epic — Datastream entity.
- STA-008 epic — Observation entity (forward consumer of this ADR).
