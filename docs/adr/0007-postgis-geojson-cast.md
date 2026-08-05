# 7 — PostGIS↔GeoJSON cast for geometry attributes

- Status: accepted
- Date: 2026-05-18
- Deciders: Collaborall (STA-003)

## Context

OGC SensorThings v1.1 defines two geometry-bearing attributes:

- `Location.location` (OGC 15-078r6 § 8.2.2) — geometry of where a Thing is.
- `FeatureOfInterest.feature` (§ 8.2.8) — geometry of what an observation
  observes.

The wire format is GeoJSON (`{"type":"Point","coordinates":[...]}` and the
named variants). The storage format on `pgsql_sta` is PostGIS
`geometry(Geometry, 4326)`. RULES.md R3.4 mandates SRID 4326 (WGS 84) so the
OGC CTS and downstream consumers can rely on a single spatial reference.

Eloquent does not natively understand the PostGIS binary type. On read,
libpq surfaces the column as a hex-encoded EWKB string; on write, an INSERT
that bound the column directly would fail with a type-coercion error from
Postgres. We need a bridge that:

1. Decodes the stored geometry into a GeoJSON associative array for the
   JsonResource pipeline.
2. Encodes an inbound GeoJSON array (or its JSON string equivalent) into a
   parameterised PostGIS expression for INSERT/UPDATE.
3. Enforces the SRID-4326 pinning at the cast layer as a defence in depth —
   the FormRequest performs a structural check first but cannot guard the
   `crs` field without duplicating PostGIS semantics.
4. Reuses across `Location` and `FeatureOfInterest` (and any future
   geometry-bearing entity).

## Alternatives considered

### A. `DB::raw` literal in `set()` (chosen)

The cast's `set()` returns an `Illuminate\Database\Query\Expression` of the
shape:

```sql
ST_GeomFromGeoJSON('{...the GeoJSON literal, PDO-quoted...}')
```

Eloquent's QueryBuilder grammar emits Expression instances verbatim into the
column list, so the INSERT/UPDATE wraps the column in the PostGIS function
without a `?` bind. The JSON literal is escaped via the active connection's
`PDO::quote()` so embedded single quotes cannot subvert the SQL.

Pros:

- One place for the encoding; the model fluent API (`$location->location = [...]`)
  works untouched.
- The cast read path (`get()`) issues a `SELECT ST_AsGeoJSON(?::geometry)`
  against the model's connection — that side keeps parameter binding.
- No need for a trait or `performInsert` override on the model.

Cons:

- The geometry value is interpolated, not bound. We accept this on the
  grounds that:
  - The only string content reaching the encoder is the GeoJSON `type`
    keyword (`Point`/`Polygon`/…) which is bounded by the spec and
    enforced by an `Rule::in(...)` whitelist at the FormRequest layer
    (see § Subsequent revisions below), and the `crs.properties.name`
    which the SRID guard whitelists. Coordinate values are numbers.
  - The interpolation is wrapped in `PDO::quote()` so even if a string
    leaked into the geometry payload it would be neutralised.
  - The FormRequest rejects free-form text in `location` before the cast
    sees the payload.
- A future change to support GeoJSON property strings (e.g. a `properties`
  member on a Feature) reopens this concern. Documented as a known
  extension point in this ADR.

### Subsequent revisions

- **2026-05-20 — Read path pushed into the SELECT (ADR-0014).**
  The `get()` round-trip described above (`SELECT ST_AsGeoJSON(?::geometry)
  AS geo` per attribute access) becomes O(N) on collection endpoints and
  on the upcoming `$expand=Locations`. ADR-0014 introduces the
  `HasGeoJsonGeometryColumns` model trait that adds
  `ST_AsGeoJSON(<table>.<column>) AS <column>` to every SELECT, so the
  cast decodes a JSON string with no extra round-trip. The fallback
  SELECT inside the cast is retained for callers that hydrate models
  without the trait (cast unit tests, factories). SRID guard and float
  normalisation are unchanged.

- **2026-05-18 — `location.type` enum lock at the FormRequest layer.**
  The "Cons" reasoning above relies on the GeoJSON `type` keyword being
  bounded by the spec. The original FormRequest implementation validated
  `location.type` as `['required', 'string']` only, which left the bound
  to `PDO::quote()` alone. `StoreLocationRequest`,
  `UpdateLocationRequest`, and `ReplaceLocationRequest` now constrain
  `location.type` to the OGC `GeoJsonGeometry` enum (matching exactly
  `docs/openapi.yaml § GeoJsonGeometry`). The contract is locked by
  `tests/Feature/Locations/GeometryTypeValidationTest.php`, which posts
  a SQL-injection-shaped `type` value and asserts STA-422 with
  `target: location.type`. The same FormRequest pattern is the template
  for FeatureOfInterest (STA-009).

### B. `WritesPostGisGeometry` trait overriding `performInsert`/`performUpdate`

Override the model's save path to extract geometry columns, call a custom
`insertGetId` that builds the INSERT statement with raw bindings (the JSON
goes into a `?` slot, the column expression is `ST_GeomFromGeoJSON(?)`).

Pros: keeps parameter binding intact for the geometry column too.

Cons: invasive — the trait has to interleave with Eloquent's timestamps,
default attribute resolution, and refresh path. Two save paths now exist on
the model (geometry vs. non-geometry columns) and the trait has to know
which columns are geometries. Higher risk of subtle drift than Option A
given the constrained inputs.

Rejected as the marginal security benefit is small compared to the
maintenance surface.

### C. Two-step save — Eloquent INSERT then raw UPDATE

Insert with a placeholder Point literal, then `UPDATE locations SET
location = ST_GeomFromGeoJSON(?) WHERE id = ?` after the model has its id.

Pros: parameter binding throughout, no trait required.

Cons: the column is `NOT NULL geometry(Geometry, 4326)` so the placeholder
must be a valid geometry; the controller does two DB round-trips per write;
the timestamps and lifecycle hooks fire twice. Rejected as clunky and
slower under load.

## Decision

Adopt Option A. The cast (`Support\Casts\PostGisGeometry`):

- Implements `CastsAttributes<array<string,mixed>|null, array<string,mixed>|string|null>`.
- `get()` issues `SELECT ST_AsGeoJSON(?::geometry) AS geo` against the
  model's connection, decodes the resulting string into an associative
  array, returns `null` for null/empty input.
- `set()` accepts an associative array or a JSON string, asserts SRID
  compatibility (see § SRID below), and returns a `Query\Expression` of
  `ST_GeomFromGeoJSON(<PDO-quoted JSON literal>)`.
- Throws `ValidationException::forField(...)` (STA-422 envelope) for
  malformed input — invalid JSON, non-object payload, or a `crs` member
  pinning a non-4326 SRID.

Every geometry-bearing model declares the cast in `casts()`:

```php
protected function casts(): array
{
    return [
        'location' => PostGisGeometry::class,
    ];
}
```

Controllers that PATCH/PUT a geometry call `$location->fill([...])->save()`
then `$location->refresh()` to pick up the round-tripped GeoJSON shape —
the model's in-memory `location` attribute is the Expression object until
refresh.

### SRID policy

SRID 4326 (WGS 84) is hardcoded in three places:

1. The migration column: `geometry(Geometry, 4326)`.
2. The cast SRID guard: payloads with `crs.properties.name` other than
   `EPSG:4326`, `urn:ogc:def:crs:EPSG::4326`, `urn:ogc:def:crs:OGC:1.3:CRS84`,
   `http://www.opengis.net/def/crs/EPSG/0/4326` are rejected with STA-422
   and `target=location`. Payloads without a `crs` member are accepted —
   GeoJSON RFC 7946 § 4 pins the default CRS to WGS 84.
3. `ST_GeomFromGeoJSON` infers SRID 4326 from the absence of a `crs`; the
   migration column constraint enforces it at INSERT.

### Coordinate precision

PostGIS stores geometry as double-precision floats. `ST_AsGeoJSON` emits
up to 9 decimal digits by default (Postgres default
`max_decimal_digits=9`). Testbed coordinate inputs use 2–5 decimal digits
(metre-scale precision on WGS 84), well within the round-trip tolerance.
If a future deviation appears (e.g. FROST emitting 15 digits via a
different `ST_AsGeoJSON` invocation), it is logged in
`OGC-COMPLIANCE.md § Deviations from FROST` rather than treated as a bug
in our cast.

### Coordinate type — always float on the wire

PostGIS's `ST_AsGeoJSON` emits whole-number coordinates as JSON integers
(`5`, not `5.0`), so a round-tripped `Polygon` with integer corners comes
back type-shifted. RFC 7946 and the testbed connector both treat
coordinate values as numbers without distinguishing int from float, but
consumer expectations and OGC CTS fixtures use floats. The cast's
`get()` therefore walks the decoded `coordinates` tree and casts every
numeric leaf to `(float)`; the controller emits responses with
`JSON_PRESERVE_ZERO_FRACTION` so `(float) 5` reaches the wire as `5.0`.
Confirmed against the STA-003 FROST runtime diff.

### Validation surface — host check, cast defence-in-depth

`FormRequest::validated()` strips unvalidated nested keys, so a cast-only
SRID guard would never see `location.crs` on HTTP requests. The
authoritative SRID check therefore runs at the FormRequest layer via the
dedicated `GeoJsonCrsIs4326` rule attached to the `location` field on
StoreLocationRequest, UpdateLocationRequest, and ReplaceLocationRequest.
The cast keeps an equivalent check as defence-in-depth for callers that
bypass the FormRequest pipeline (model factories, console seeders).

## Consequences

Positive:

- One audited cast handles every geometry column. Adding `FeatureOfInterest`
  in STA-009 is a single line in its `casts()` array.
- GeoJSON shapes round-trip through `Model::create()` / `fill()` /
  `refresh()` without controllers needing to know about PostGIS.
- The SRID guard short-circuits payloads that would otherwise produce
  silently mis-georeferenced rows in the database.

Negative:

- One narrow case where parameter binding is bypassed. Mitigated by
  `PDO::quote()` and bounded inputs; revisited if GeoJSON `properties`
  with user strings ever lands on a geometry column.
- The model's in-memory `location` attribute is an Expression after `save()`
  until `refresh()` runs. Controllers must call refresh before serialising
  to the client — locked in by Pest tests.

Neutral:

- The cast is host-agnostic. It depends on the existence of `ST_AsGeoJSON`
  and `ST_GeomFromGeoJSON` on the model's connection, which the
  `ExtensionGuard` already enforces on boot.

## References

- OGC 15-078r6 § 8.2.2 — Location entity (location attribute).
- OGC 15-078r6 § 8.2.8 — FeatureOfInterest entity (feature attribute).
- GeoJSON RFC 7946 § 4 — CRS pinning.
- RULES.md R3.4 — geometry(Geometry, 4326) + GIST index.
- `src/Support/Casts/PostGisGeometry.php` — implementation.
- `tests/Unit/Support/Casts/PostGisGeometryTest.php` — cast unit tests.
- `tests/Feature/Locations/GeometryRoundTripTest.php` — round-trip lock.
- Issue: STA-003.
