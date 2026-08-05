# 6 — Empty JSON Map columns serialise as `{}` via the `JsonObject` cast

- Status: accepted
- Date: 2026-05-18
- Deciders: Collaborall (STA-002 review fixes)

## Context

OGC 15-078r6 defines several entity attributes as JSON **Map** (object):

- `Thing.properties` (§ 8.2.1)
- `Sensor.properties` (§ 8.2.5)
- `ObservedProperty.properties` (§ 8.2.6)
- `Datastream.properties` (§ 8.2.4)
- `FeatureOfInterest.properties` (§ 8.2.8)
- `Observation.parameters` (§ 8.2.7)
- `Location.properties` (§ 8.2.2)

The spec is unambiguous: these are JSON Maps, not Arrays. An empty value
must therefore serialise as `{}`, never as `[]`. OGC CTS implementations
and downstream clients (FROST consumers, the testbed dashboard, the
connector validator) parse the shape strictly and a value of `[]` is
rejected as a non-conformant payload.

Laravel's default casting collapses the distinction:

1. PostgreSQL `jsonb` column stores the literal `{}` produced by the
   migration default.
2. Eloquent's `'properties' => 'array'` cast calls `json_decode(..., true)`,
   which produces an associative array. JSON `{}` and JSON `[]` both decode
   to PHP `[]` — the empty-object vs. empty-array distinction is lost.
3. The `JsonResource` round-trips the value back through `json_encode`,
   which emits `[]` for an empty PHP array.

Net effect: `POST /v1.1/Things {"name":"X"}` writes `{}` to the database,
but `GET /v1.1/Things(1)` responds with `"properties":[]`. The same bug
would propagate to seven more entities as they land in STA-003+.

Alternatives considered:

1. **Resource-level `IotMap::wrap($value)` helper.** A tiny `wrap(mixed): stdClass|array`
   helper, invoked by every entity resource at serialisation time. Works
   but spreads the concern across eight resources and is easy to forget
   when a future resource adds a new Map field.
2. **`JSON_FORCE_OBJECT` flag on the response encoder.** Forces every
   nested empty array in the payload to an object, including legitimately
   empty arrays elsewhere (`value: []` collection envelopes, future array
   attributes). Rejected — it overreaches.
3. **Custom Eloquent cast (chosen).** Localises the shape concern at the
   attribute boundary. Once an entity declares `'properties' => JsonObject::class`,
   the rest of the pipeline (`fill`, `save`, `refresh`, `JsonResource`)
   round-trips the object shape correctly without any caller knowing.

## Decision

Add `Support\Casts\JsonObject` — a `CastsAttributes` implementation that:

- On read: decodes the JSONB value; returns `stdClass` when the decoded
  value is the empty map `{}`, an associative array when the map is
  populated, or `null` when the column is NULL.
- On write: encodes `stdClass` (empty or otherwise) and PHP arrays as JSON
  objects; the literal `{}` is emitted for the empty case rather than
  relying on `JSON_FORCE_OBJECT`, which would over-coerce.
- Accepts pre-encoded JSON strings unchanged so seeders that write JSON
  literals keep working.

Every entity that exposes an OGC Map attribute declares it through this
cast — e.g. `protected function casts(): array { return ['properties' => JsonObject::class]; }`.

STA-003 (Location) onwards inherits the fix automatically: declare the
cast, write a resource that returns the attribute, and the Map shape is
correct end-to-end.

## Consequences

Positive:

- Empty Map columns serialise as `{}` for every entity that uses the
  cast — single point of enforcement.
- Resources no longer need bespoke `?? new stdClass` fallbacks; they may
  retain them as defence in depth for `null` columns.
- The cast is host-agnostic: it does not depend on `pgsql_sta` semantics
  and works against any JSON column.

Negative:

- The attribute type is now `stdClass|array<string, mixed>|null` rather
  than plain `array|null`; PHPStan and downstream consumers must accept
  the union. The shape is still iterable, so consumers that read keys
  via array access continue to work.

Neutral:

- Pest assertions that compare against an associative array continue to
  pass for populated maps. Empty-map tests assert the literal JSON body
  contains `"properties":{}`, not the PHP-decoded shape (PHP cannot
  distinguish `{}` from `[]` after `json_decode($body, true)`).

## References

- OGC 15-078r6 § 8.2.1 — Thing.properties as a JSON Map.
- RULES.md R4.1 — JSON keys are PascalCase and shapes follow the spec.
- `src/Support/Casts/JsonObject.php` — implementation.
- `src/Entities/Thing.php` — first adopter.
- `tests/Feature/Things/StoreTest.php` — `properties` shape assertion.
- Issue: STA-002 review feedback.
