# 12 — FeatureOfInterest auto-resolution on Observation insert

- Status: accepted
- Date: 2026-05-19
- Deciders: Collaborall (STA-008)

## Context

OGC SensorThings § 10.2.1 specifies that a `POST /Observations` request
**may** omit the `FeatureOfInterest@iot.id` reference, in which case the
server is required to derive the FoI from the Datastream's Thing's
"current Location":

> If a `FeatureOfInterest` is not provided, the SensorThings service
> shall generate a `FeatureOfInterest` from the `Location` of the
> `Thing` associated to the `Datastream` of the `Observation`.

The reference implementation (FROST) implements this by snapshotting the
Location into a fresh FoI row on each insert. The STA-008 epic asks us
to match FROST's observable behaviour while making the resolution
algorithm explicit and the edge cases well-defined.

## Decision

Resolution is delegated to a dedicated service
`Collaborall\TestbedSensordataServer\Services\FeatureOfInterestResolver`.
The controller (and any future bulk-POST consumer) calls
`resolver->resolve(int $datastreamId, ?int $providedFoiId): int` and
receives the FoI id to persist on the Observation row.

### Algorithm

1. **Explicit FoI supplied** (`$providedFoiId !== null`): the resolver
   confirms the row exists on `pgsql_sta` and returns its id. The
   FormRequest already validated existence via `IotIdReference`, but
   the service re-checks because it is also reachable from non-HTTP
   call sites (bulk-POST in a follow-up ticket, console seeders, etc.).

2. **No FoI supplied** (`$providedFoiId === null`):
   - Resolve the Thing's "current Location" via a two-tier lookup
     (see "Current Location" subsection below). If neither tier
     produces a Location, throw `ConflictException::forFoiAutoResolveMissingLocation($datastreamId)`
     which surfaces an STA-409 with `target: FeatureOfInterest` per
     OGC § 10.2.1's ambiguous case.
   - Otherwise create a fresh `FeatureOfInterest` row that snapshots
     the Location's geometry, encoding and name. The new FoI's
     `description` is the literal string
     `"Auto-derived from Location(N)."` so consumers can trace the
     provenance.

### "Current Location" — two-tier resolution

The `thing_locations` pivot carries **no timestamp column**: STA-003's
migration declares it with a composite primary key `(thing_id,
location_id)` and cascading FKs only (verify in
`database/migrations/2026_05_18_000201_create_thing_locations_table.php`).
The temporal information about "current Location" therefore does not
live on the pivot itself — it lives one layer up, in the
`historical_locations` log written by the STA-004 trigger
(ADR-0009). The resolver matches that source-of-truth:

- **Primary tier — HistoricalLocation log.**
  `$thing->historicalLocations()->latest('time')->with('locations')->first()?->locations?->first()`.
  The most recent HL row for the Thing is the snapshot of the
  Thing↔Location set captured at the latest mutation; its Locations
  pivot points at the "current" Location set. We pick the first
  Location of that set as the snapshot source.

- **Fallback tier — `locations.id DESC` on the `thing_locations`
  pivot.** Triggered only when the Thing has zero HistoricalLocation
  rows. This covers Things seeded directly via raw DB insert
  (`DB::table('thing_locations')->insert(...)` or seeder fixtures)
  that bypassed the Eloquent observer and therefore never produced
  an HL row. Ordering by `locations.id DESC` is the deterministic
  proxy for "most recently created Location attached to the Thing"
  in the absence of any temporal information.

The resolver's accuracy depends on the STA-004 trigger being active
(ADR-0009). Things added via `DB::table('thing_locations')->insert(...)`
bypass the observer and fall to the id-DESC tiebreaker; production
ingestion paths go through `Thing::locations()->attach(...)` (which
uses `ThingLocationPivot` and fires the observer per ADR-0009 + the
lessons-learned entry "Eloquent does not fire pivot model events on
the default Pivot class") and therefore land in the primary tier.

See also the lessons-learned entry "OGC § 10.2.1 FoI auto-resolution
needs 'current Location' without a pivot timestamp" — that note
records the original `created_at`-based design hitting the missing
column and the redesign to the HL-log-first algorithm.

### Snapshot semantics — fixed at insert time

Per OGC § 10.2.1 the FoI snapshot is **fixed at insert time** and does
NOT track subsequent Thing.Locations mutations. Once an Observation
exists with `feature_of_interest_id = N`, mutating the Thing's
Locations does not retroactively update existing Observations.

A future PATCH on an Observation can change its FoI explicitly, but the
"track the Thing's Location" behaviour only ever applies on insert.

### Deduplication — out of scope for v1

Every auto-resolve creates a new FeatureOfInterest row, even when the
Thing's Location has not changed since the previous Observation. OGC
does not define a deduplication key for auto-derived FoIs; adding one
would create client-visible behaviour that is hard to walk back later.
The trade-off:

- Pro: simple, deterministic, every Observation has a clean snapshot
  matching the Location state at insert time.
- Con: a high-frequency Datastream auto-resolving against a stable
  Thing.Location accumulates a FoI row per Observation. The
  `features_of_interest` table grows roughly in step with the
  `observations` hypertable.

Production deployments with high-volume Datastreams should supply the
FoI explicitly on each insert and reuse a long-lived FoI row. A future
ticket can revisit deduplication if the testbed surfaces a concrete
deduplication key (e.g. spatial-geometry-equality plus encoding-equality).

### STA-422 vs STA-409 split

The decision tree above splits the failure modes into two clean status
codes:

- **STA-422** — explicit `FeatureOfInterest@iot.id` references a
  non-existent row. Caught at the FormRequest layer by
  `IotIdReference`.
- **STA-409** — no FoI was supplied AND the Datastream's Thing has no
  Locations. The state of the data conflicts with the requested
  operation; the client must either attach a Location to the Thing or
  supply an explicit FoI.

This split mirrors STA-005's status-code policy for Datastream FK
violations: 422 for client-input errors, 409 for state conflicts.

## Alternatives considered

1. **Reject `POST /Observations` without `FeatureOfInterest@iot.id` —
   force clients to always be explicit.** Cleaner from a server
   perspective (no snapshotting, no deduplication question) but breaks
   the OGC § 10.2.1 contract. Rejected.

2. **Resolve to an existing FoI when one already snapshots the same
   Location geometry.** The spec doesn't define what "same" means
   (exact geometry equality, spatial intersection, common provenance?).
   Adding heuristics here would put server-controlled deduplication
   semantics on the wire, which is hard to walk back. Rejected for v1.

3. **Auto-derive without persisting — emit the FoI synthesised at read
   time from the Thing's current Location.** Cleanest storage shape but
   breaks the "snapshot at insert time" semantic in § 10.2.1, since
   reads would see a different FoI after the Thing's Location moved.
   Rejected.

## Consequences

Positive:

- Spec-aligned (§ 10.2.1) auto-derivation with explicit edge-case
  handling.
- The `FeatureOfInterestResolver` is a single chokepoint reachable from
  HTTP and from future bulk-POST paths.
- Snapshot semantics are deterministic and auditable.

Negative:

- The `features_of_interest` table grows alongside the `observations`
  hypertable under auto-resolve traffic. High-volume Datastreams
  should supply the FoI explicitly to avoid this. The README and the
  OpenAPI spec call this out for callers.

## References

- OGC 15-078r6 § 10.2.1 — Auto-derivation of FoI from Thing's Location.
- OGC 15-078r6 § 8.2.7 — Observation entity.
- ADR-0011 — Observation hypertable design.
- `src/Services/FeatureOfInterestResolver.php` — implementation.
- `tests/Feature/Observations/FoiAutoResolveTest.php` — three pinned
  scenarios (auto-resolve success, auto-resolve failure, explicit FoI).
- Issue: STA-008.
