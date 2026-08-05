# 11 — Observation TimescaleDB hypertable

- Status: accepted
- Date: 2026-05-19
- Deciders: Collaborall (STA-008)

## Context

OGC SensorThings § 8.2.7 — the `Observation` entity is the highest-volume
member of the API. A single Datastream can accumulate millions of rows
across the testbed's lifetime; query patterns are dominated by
"latest-N-on-this-Datastream" and time-window scans. Standard B-tree
indexing on a vanilla Postgres table degrades as the row count grows,
and the testbed has explicitly chosen TimescaleDB as the storage layer
(ADR-0003 lists `timescaledb` and `postgis` as required extensions).

STA-008 folds in the (originally-separate) STA-011 — the hypertable is
not a follow-up, it lands with the entity.

## Alternatives considered

1. **Plain Postgres table, B-tree on `(datastream_id, phenomenon_time)`**.
   Simpler — no extension dependency. Rejected because ADR-0003 already
   makes `timescaledb` mandatory and one of the major selling points to
   the tender judges is "designed for sensor-data volume from day one."

2. **`pg_partman`-managed range partitioning**. Native Postgres
   partitioning, no TimescaleDB. Rejected because TimescaleDB gives us
   chunk pruning, continuous aggregates (future) and a single tool to
   reason about. Operating two partitioning systems doubles the
   surface area.

3. **TimescaleDB hypertable on `phenomenon_time`** (chosen).

## Decision

The `observations` table is created as a TimescaleDB hypertable with:

- **Partition column**: `phenomenon_time` (TIMESTAMPTZ NOT NULL). The
  dominant access pattern slices by this column.
- **Chunk interval**: `INTERVAL '1 day'`. Testbed-appropriate — at
  expected volumes (single-digit thousands of rows per day per
  Datastream during the demo) one chunk per day produces 365 chunks per
  Datastream per year. Production deployments tune this via a follow-up
  ticket; the value is captured here so the rationale is auditable.
- **Composite primary key**: `(id, phenomenon_time)`. TimescaleDB
  requires the partition column to be part of every unique constraint
  on the hypertable. `id` is kept globally unique by the dedicated
  sequence `observations_id_seq` attached after `create_hypertable`, so
  the composite shape is invisible to single-row Eloquent operations
  (`Model::find($id)` still works because the sequence never reuses ids).
- **Composite index**: `(datastream_id, phenomenon_time DESC)`. Backs
  the "latest Observations for this Datastream" query exactly and
  composes with TimescaleDB chunk pruning (the chunk-elimination plan
  consumes the same time predicate).
- **Sequence wiring**: `CREATE SEQUENCE observations_id_seq`, then
  `ALTER TABLE observations ALTER COLUMN id SET DEFAULT
  nextval('observations_id_seq')`, then `ALTER SEQUENCE
  observations_id_seq OWNED BY observations.id`. The sequence is
  attached **after** `create_hypertable` because converting a SERIAL/
  bigserial-backed column into a hypertable is awkward — the conversion
  succeeds against a plain BIGINT column and the sequence is glued on
  afterwards.
- **Retention policy**: none for v1. The testbed dataset is small enough
  to retain in full; production retention is a follow-up ticket.

The full DDL lives in
`database/migrations/2026_05_19_000800_create_observations_table.php`.

## Key design decisions

### #1 — `result` is NOT cast at the Eloquent layer

OGC § 8.2.7 admits any JSON value for `result` — scalar number, string,
boolean, vector, complex Map. The package's `JsonObject` cast would
coerce scalars into Maps (an empty `{}` shape for the empty case), which
breaks the spec contract. We deliberately leave `result` uncast on the
`Observation` model:

- Single-row writes encode the value in `ObservationController` via
  `json_encode(..., JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)`
  and pass the raw JSON string to Eloquent.
- Single-row reads use `$observation->getRawOriginal('result')` in
  `ObservationResource::decodeResult()` and `json_decode` it back to the
  native value at emission time.
- Bulk insert in `ObservationStore::bulkInsert()` follows the same
  encode-at-the-edge rule.

`result_quality` and `parameters` ARE Maps per § 8.2.7 — they use
`JsonObject` per ADR-0006.

### #2 — Composite-PK Eloquent semantics

Eloquent assumes a single-column primary key by default. The `(id,
phenomenon_time)` composite PK works fine for single-row operations
because `id` is uniquely sequence-assigned:

- `Model::find($id)` returns the (unique) row with that id.
- `$row->save()` and `$row->delete()` emit `WHERE id = ?` clauses that
  are equally selective.
- Bulk operations go through `ObservationStore` and use the Query
  Builder directly, sidestepping Eloquent's PK assumptions altogether.

Tests under `tests/Feature/Observations/` exercise the single-row CRUD
path end-to-end against the real hypertable to catch any regression in
this implicit-unique-id assumption.

### #3 — `validTime` is emit-only with literal `null`

OGC § 8.2.7 defines `validTime` as a TimeInterval describing when the
observed phenomenon was valid. V1 does not store this field — it is
out of scope per the STA-008 epic's `Out of scope` section. The resource
emits literal `null` (per ADR-0006 always-emit policy) so clients can
rely on the key being present without having to defend against
missing-key cases.

### #4 — FK ON DELETE RESTRICT mirrors STA-005

Both FKs (`datastream_id`, `feature_of_interest_id`) are `ON DELETE
RESTRICT` for the same reason STA-005 chose RESTRICT on the three
Datastream parents: orphaning Observations is data-loss-by-default.
The parent controllers (`DatastreamController::destroy`,
`FeatureOfInterestController::destroy`) carry a Pest-locked pre-check
that returns STA-409 with `target` pointing at the parent path when
dependents exist.

## Rollback

`down()` drops the underlying table. TimescaleDB drops the hypertable
definition and all its chunks automatically when the underlying table
is dropped; the `observations_id_seq` is owned by `observations.id` and
is dropped with the column. The migration round-trip test (run as
part of Gate 5) exercises the forward → backward → forward path.

## Consequences

Positive:

- Single canonical storage path for the highest-volume entity, matching
  the architectural commitment in ADR-0003.
- Chunk pruning + the composite index back the dominant query pattern
  natively.
- Future work (continuous aggregates, retention policies, compression
  policies) lands cleanly on top of the hypertable shape.

Negative:

- The composite PK forces an Eloquent caveat (see #2). The mitigation
  is a sequence-backed unique id; the trade-off is documented here.
- The `result` field is uncast at the Eloquent layer, which means
  consumers must use `getRawOriginal` + JSON-decode rather than the
  Eloquent attribute accessor. This is centralised in
  `ObservationResource::decodeResult()` so the surface area is one
  method.

## References

- OGC 15-078r6 § 8.2.7 — Observation entity.
- ADR-0003 — Postgres + TimescaleDB + PostGIS.
- ADR-0006 — Object Map serialisation (applies to `result_quality` and
  `parameters`, not `result`).
- TimescaleDB docs — `create_hypertable`, partition keys, chunks.
- Issue: STA-008.
