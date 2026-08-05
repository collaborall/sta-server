# 14 — Push PostGIS→GeoJSON conversion into the SELECT (geometry cast memoisation)

- Status: accepted
- Date: 2026-05-20
- Deciders: Collaborall (STA-019)

## Context

ADR-0007 chose a `CastsAttributes` shim (`PostGisGeometry`) to bridge the
PostGIS binary column and the GeoJSON wire format. Its read path was the
straightforward one:

```php
$row = $connection->selectOne(
    'SELECT ST_AsGeoJSON(?::geometry) AS geo',
    [$value],
);
```

Eloquent invokes `CastsAttributes::get()` on every attribute access, so a
single `$location->location` lookup cost two queries: the original SELECT
plus the cast's `SELECT ST_AsGeoJSON(...)`. For `Locations({id})` /
`FeaturesOfInterest({id})` the doubling is invisible. As soon as
collection endpoints (`/v1.1/Locations`, `/v1.1/Locations?$top=100`) and
the upcoming `$expand=Locations` (STA-010) start serialising N rows in a
single request, the cost becomes N extra round-trips. A 100-row listing
already pays 100 extra round-trips just for geometry decoding.

This was filed as STA-019, originating from the STA-003 code review run
("Recommended #6"). The fix had to land before `$expand` made the cost
linear in the result set.

## Alternatives considered

### A. Per-instance memoisation on the cast

Hold a `WeakMap<Model, array<string, GeoJson>>` on the cast and short-
circuit `get()` when the same model/attribute pair is asked twice. PHP
8.0+ ships WeakMap, so the lifecycle is tied to the model instance.

Pros:

- Behavioural change is invisible to the model — same SELECT shape, same
  fallback on cache miss, no surface area for SELECT-rewriting bugs.

Cons:

- Static state inside the cast. Tests have to reset it between cases;
  long-running workers risk leaking entries until the GC sweeps weak
  refs.
- `Model::refresh()` and `Model::syncOriginal()` invalidate the cached
  result — the cast has to hook the model's lifecycle to drop the
  entry. That's a non-trivial coupling between two layers.
- Still pays the round-trip on the *first* access — only the second and
  later hits are free. The N-row collection case is unaffected; the
  round-trip count drops only when the same row is serialised twice in
  one request, which is rare in practice.

Rejected.

### B. Push `ST_AsGeoJSON(...)` into the original SELECT (chosen)

Add an opt-in model trait (`HasGeoJsonGeometryColumns`) that registers a
global Eloquent scope. The scope adds
`ST_AsGeoJSON(<table>.<column>) AS <column>` to every query the model
issues. PostgreSQL returns both the original geometry column (as
hex-EWKB) and the aliased GeoJSON string; PDO's `FETCH_OBJ` keeps the
last value with a given property name, so the GeoJSON string wins. The
cast's `get()` checks for a leading `{` and decodes directly without a
fallback round-trip.

Pros:

- Round-trip count for a 100-row `/v1.1/Locations` listing drops from
  `1 + 100` to `1` for the geometry decode. Same for `$expand=Locations`
  once it lands.
- No per-instance cache state. Eloquent's normal hydration carries the
  decoded value through `refresh()`, `fresh()`, and pivot-aware
  `BelongsToMany::get()` automatically.
- The conversion happens in PostgreSQL where it is essentially free —
  the planner already touches the geometry column to satisfy the SELECT.
- The cast keeps its fallback (`SELECT ST_AsGeoJSON(?::geometry)`) so
  model factories, console seeders, and tests that bypass the trait
  still see the canonical GeoJSON shape. ADR-0007's SRID guard and
  float normalisation behaviour are preserved verbatim.
- Per-model opt-in (via the static `geoJsonGeometryColumns()` method)
  means non-geometry models pay zero overhead and the trait carries no
  hidden global behaviour.

Cons:

- The SELECT carries the geometry column twice on the wire (once from
  `<table>.*`, once from the alias). Wire bytes overhead is bounded by
  the geometry size and is dwarfed by the round-trip saving.
- Manual queries that bypass the Eloquent model (`DB::table('locations')`)
  do not pick up the rewrite. Those callers were already responsible for
  decoding the geometry themselves and still are.
- The scope's `addSelect()` flips the query's implicit `select *` to an
  explicit `select <table>.*` plus the alias expression. Behaviour is
  identical for `*`-style fetches; downstream code that mutates
  `$builder->getQuery()->columns` directly would need to be aware. Today
  there is no such code in the package.

### C. Hand-rolled EWKB parser in PHP

Decode the hex-EWKB to coordinates in PHP without touching Postgres at
all. Removes the second round-trip without the SELECT-rewrite gymnastics.

Pros: zero extra DB work, no trait, no scope.

Cons: re-implements a non-trivial slice of PostGIS in PHP. EWKB has
SRID-flagged headers, byte-order quirks, and per-geometry-type encodings
(Point / LineString / Polygon / MultiPoint / MultiLineString /
MultiPolygon / GeometryCollection). Maintaining a parser keeps the cast
in lock-step with libpq/PostGIS versions and adds a meaningful new
attack surface for malformed input — exactly what RULES R5.5 calls out.
Rejected as a maintenance liability with no upside over Option B.

## Decision

Adopt Option B. Implementation:

- `src/Support/Concerns/HasGeoJsonGeometryColumns.php` — the model trait.
  Adopting models declare `geoJsonGeometryColumns()` (static, list of
  column names). The trait's `bootHasGeoJsonGeometryColumns()` adds an
  anonymous-class global scope that:
  1. Sets the query's `$columns` to `[<table>.*]` if it was null (so the
     subsequent `addSelect()` does not strip the implicit `*`).
  2. Appends `ST_AsGeoJSON(<table>.<column>) AS <column>` (wrapped via
     the query grammar's `wrap()` for identifier escaping) for each
     listed column.
- `Location` and `FeatureOfInterest` adopt the trait and list their
  geometry attributes (`location` and `feature` respectively).
- `PostGisGeometry::get()` short-circuits on a leading `{` in the raw
  `$value` and decodes directly. The fallback `SELECT ST_AsGeoJSON(...)`
  path is retained for callers that hydrate the model without the global
  scope (cast unit tests, eventual `DB::table` callers).

The cast's `set()` path is unchanged. ADR-0007's contract (Expression
returned from `set()`, SRID guard, float normalisation) is preserved.

## Consequences

Positive:

- Geometry decode is now `O(1)` queries per request rather than `O(N)`
  rows. `$expand=Locations` (STA-010) can land without surfacing a
  perf regression.
- The trait pattern generalises: any future geometry-bearing model
  (e.g. a hypothetical `Trajectory` entity) opts in with two lines.
- The cast's fallback path keeps the unit tests honest — they exercise
  the round-trip locally without the global scope.

Negative:

- The SELECT emits the geometry column twice. Logical only — wire bytes
  add up to ≤ `pg_column_size(location)` bytes per row, which is small
  for the testbed's typical geometries (Point ~32 bytes, Polygon a few
  hundred). Trade is overwhelmingly net positive.
- Anyone wiring a new `DB::table('locations')->select(...)->get()` path
  (i.e. bypassing Eloquent) must handle the EWKB themselves. The package
  has no such path today; the trait does not promise to work outside
  Eloquent.

Neutral:

- The `PostGisGeometry` cast keeps a database connection import for the
  fallback path. Removing it would force the unit tests to seed a fake
  GeoJSON string directly, which loses test coverage of the EWKB path.
- (STA-026) Eloquent's aggregate path (`Builder::count()` →
  `Builder::aggregate('count')`) stores the aggregate spec on the
  underlying query and the grammar emits *only* the aggregate, so the
  trait's `addSelect('ST_AsGeoJSON(...) AS <col>')` does not appear in
  the count SQL. The shape is the canonical
  `select count(*) as aggregate from "<table>"`. Locked by
  `tests/Feature/Locations/GeometryQueryCountTest.php::counts Locations
  under the HasGeoJsonGeometryColumns trait without erroring`.

## References

- OGC 15-078r6 § 8.2.2 — Location entity (location attribute).
- OGC 15-078r6 § 8.2.8 — FeatureOfInterest entity (feature attribute).
- ADR-0007 — original cast contract (this ADR amends its read path).
- `src/Support/Concerns/HasGeoJsonGeometryColumns.php` — trait.
- `src/Support/Casts/PostGisGeometry.php` — cast.
- `tests/Feature/Locations/GeometryQueryCountTest.php` — N+1 lock.
- Issue: STA-019. Origin: STA-003 code review "Recommended #6".
