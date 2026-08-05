# 9 — HistoricalLocation mutation trigger

- Status: accepted
- Date: 2026-05-18
- Deciders: Collaborall (STA-004)

## Context

OGC 15-078r6 § 8.2.3 mandates that whenever a Thing's set of associated
Locations changes (per § 8.2.1.1: a Thing has 0..* Locations through the
`thing_locations` pivot), the server records a HistoricalLocation row
capturing the Thing, the moment of the change, and the snapshot of
Locations associated at that instant.

STA-003 emitted `HistoricalLocations@iot.navigationLink` on both Thing and
Location responses to satisfy § 8.2.1 / § 8.2.2 — but deferred the
implementation of both the entity and the trigger to STA-004. The
navigation-link targets currently 404 (see
`tests/Feature/Locations/ShowTest.php::'exposes a HistoricalLocations link
whose target currently returns STA-404'`).

STA-004 must close the loop by:

1. Landing the `HistoricalLocation` entity (CRUD, nested paths, OpenAPI).
2. Wiring an auto-trigger so any mutation of `Thing::locations()`
   (`attach`, `detach`, `sync`) creates a HistoricalLocation row.

This ADR pins **how** the trigger is implemented.

## Alternatives considered

1. **Explicit recorder invocation in every controller that mutates the
   pivot.** Cleanest from a "single chokepoint" perspective on the day a
   single controller path exists, but the package will grow more mutation
   sites as STA-005..STA-009 land (Datastream creation flows, ant-backend
   integration hooks, future bulk-insert endpoints). Every new mutation site
   would have to remember to call the recorder; the only enforcement is
   review. Rejected on grounds of "easy to forget, no compiler-help".

2. **`BelongsToMany` lifecycle events on `Thing::locations()`.** Eloquent
   does not emit pivot-row events on the default
   `Illuminate\Database\Eloquent\Relations\Pivot` — it only emits them when
   the relation declares `using(CustomPivot::class)` and the custom pivot
   class boots model events like every other Eloquent model. So this option
   really collapses to **option 3**.

3. **Custom Pivot model + observer (chosen).** Replace the default
   `Pivot` on `Thing::locations()` and `Location::things()` with a
   package-owned `ThingLocationPivot` class. Attach an Eloquent
   `Observer` that fires on `created` and `deleted` events of the pivot,
   delegating snapshotting to `HistoricalLocationRecorder`. Any code path
   that uses the relation's `attach/detach/sync` API — controllers, tests,
   future bulk handlers — automatically triggers the recorder without
   having to opt in. The single source of truth is at the persistence
   layer, not the controller layer.

4. **Direct DB trigger (PL/pgSQL on the pgsql_sta connection).** Robust
   against ORM-bypass paths (raw SQL inserts on `thing_locations`), but
   binds the server to a Postgres-specific feature and moves business
   logic out of the package surface where it is hard to discover and
   harder to test (Pest cannot easily assert on PL/pgSQL behaviour).
   Rejected for v1; revisit if we ever expose a raw-SQL bulk endpoint.

## Decision

Adopt **option 3 — custom Pivot model + observer**:

- `src/Entities/ThingLocationPivot.php` extends
  `Illuminate\Database\Eloquent\Relations\Pivot`, bound to the
  `thing_locations` table on `pgsql_sta`. It exists solely so that
  Eloquent fires `created` / `deleted` model events on every pivot-row
  insert / delete.
- `src/Entities/Observers/ThingLocationPivotObserver.php` listens to
  those events. On either, it resolves the affected Thing by
  `thing_id` and calls
  `HistoricalLocationRecorder::record($thing, null, now())`.
- `src/Services/HistoricalLocationRecorder.php` is the single entry
  point for inserting `historical_locations` rows. It is also used by
  `HistoricalLocationController::store()` / `replace()` so direct POSTs
  share the idempotency path.
- `SensorThingsServiceProvider::boot()` calls
  `ThingLocationPivot::observe(ThingLocationPivotObserver::class)` after
  the route group is wired so the observer is active for every request.

`Thing::locations()` and `Location::things()` both declare
`->using(ThingLocationPivot::class)` so the relation hydrates pivot
rows as instances of the custom class — without this declaration the
events would never fire on the default `Pivot`.

### Idempotency rule

The recorder truncates the trigger time to whole seconds and looks for an
existing `(thing_id, time)` HistoricalLocation row before inserting:

```
$time = ($at ?? CarbonImmutable::now())->toImmutable()->startOfSecond();
$existing = HistoricalLocation::where('thing_id', $thingId)->where('time', $time)->first();
if ($existing) reuse it; else insert.
```

Then the recorder calls `syncWithoutDetaching` on the snapshot's
`historical_location_locations` pivot. Re-recording the same snapshot in
the same second is a no-op on the snapshot row and additive (never
destructive) on its Locations pivot.

**Scope of immutability.** "Immutable once recorded" applies to the
*recorder path* only — i.e. the auto-trigger (pivot observer) and direct
POSTs to `/HistoricalLocations` that route through
`HistoricalLocationRecorder::record()`. Those paths defend the historical-
record invariant: an existing `(thing_id, second)` snapshot is reused and
its Locations pivot is grown additively via `syncWithoutDetaching`.

The CRUD endpoints `PATCH /HistoricalLocations({id})`
(`HistoricalLocationController::update()` ~L124) and
`PUT /HistoricalLocations({id})` (`HistoricalLocationController::replace()`
~L143) deliberately diverge from this rule: a client explicitly editing a
HistoricalLocation may replace its Locations set, so those methods call
`sync()` (destructive) on the snapshot's Locations pivot. This split is
intentional — the recorder defends the historical-record invariant against
implicit mutations; the CRUD endpoints respect the OGC spec's mutation
contract for explicit client writes (§ 9.3.5 PUT / § 9.3.4 PATCH).

This matters because `BelongsToMany::sync([...])` is implemented in
Eloquent as N inserts + M deletes against the pivot. Without the rule, a
single `sync($newSet)` call would emit one HistoricalLocation per pivot
row touched — incorrect per OGC § 8.2.3 which describes "the mutation"
in the singular.

### Behaviour at write paths

| Path | Recorder fires via | Rows created |
|---|---|---|
| `Thing::locations()->attach($id)` | observer `created` | 1 (or reuses existing) |
| `Thing::locations()->detach($id)` | observer `deleted` | 1 (or reuses existing) |
| `Thing::locations()->sync([...])` | observer per row, deduped by recorder | 1 per second of mutation |
| `POST /HistoricalLocations` | controller calls recorder explicitly | 1 (or reuses existing) |
| `PUT /HistoricalLocations(id)` | controller manages snapshot directly | 0 (in-place replace) |
| `DELETE /HistoricalLocations(id)` | bypasses recorder | 0 (removal only) |

The observer never participates in the inverse `Location::things()`
relation's lifecycle: the pivot is the same physical table, so events
fire identically regardless of which side initiated the change.

### Backfill / migration policy

The migration is forward-only. Existing rows in `thing_locations` at the
time of `php artisan migrate` produce no HistoricalLocation entries. The
spec does not require backfill (§ 8.2.3 describes the trigger going
forward), and inferring a synthetic "time" for the pre-existing
associations would be fabrication. If a future ticket needs a backfill
it can call `HistoricalLocationRecorder::record($thing, $ids, $at)`
explicitly with a chosen timestamp.

## Test obligation

- `tests/Feature/HistoricalLocations/AutoTriggerTest.php` —
  attach / detach / sync / idempotency pin.
- `tests/Feature/HistoricalLocations/{Index,Show,Store,Update,Destroy}Test.php` —
  direct CRUD coverage.
- `tests/Feature/HistoricalLocations/PropertiesShapeTest.php` — asserts
  the entity has **no** `properties` field (inverse of ADR-0006 — the
  HistoricalLocation entity is properties-less per OGC § 8.2.3).
- `tests/Feature/Things/NestedHistoricalLocationsTest.php` and
  `tests/Feature/Locations/NestedHistoricalLocationsTest.php` — the two
  new `Route::staNavigation` adopters.
- `tests/Feature/RouteRegistrationTest.php` extended with bidirectional
  prefix locks for the 6 new entity-set routes plus the 2 new nested
  routes.

## Consequences

Positive:

- One pivot mutation = at most one HistoricalLocation row per second,
  regardless of which mutation API the caller used.
- Future write paths (STA-005..STA-009 ant-backend hooks, bulk inserts)
  inherit the trigger without code changes — they just have to go
  through Eloquent's relation API.
- The persistence layer is the single source of truth; the controller
  layer cannot accidentally skip the trigger.

Negative:

- A raw `DB::table('thing_locations')->insert(...)` call bypasses
  Eloquent and so bypasses the observer. The package does not perform
  such inserts, but a host application could. Documented here so
  reviewers flag any future direct-SQL pivot writes.
- The custom pivot class is required even though we use no extra pivot
  columns. The cost is one tiny class — the alternative (no custom
  pivot, no observer, every controller remembers to call the recorder)
  is worse.
- `sync()` semantics within a single second collapse to one row, which
  is correct per the spec but may surprise developers who expect a
  delete-row + insert-row to produce two HistoricalLocations. The
  AutoTriggerTest documents the rule.
- The idempotency window is a one-second bucket aligned on
  `startOfSecond()`. The inverse surprise of the `sync()` collapse: an
  `attach(L1)` at `t = 10:00:00.999` followed by `attach(L2)` at
  `t = 10:00:01.001` straddles the second boundary and produces **two**
  HistoricalLocation rows for what a caller may consider one logical
  burst of mutations. The one-second bucket is the simplest defensible
  policy given the spec's silence on burst semantics; any tighter window
  would still have a boundary, and any wider window (per-request,
  per-transaction) would couple the recorder to the request lifecycle.
  Pinned by the burst-across-boundary case in
  `AutoTriggerTest` (`records two HistoricalLocations when attach calls
  straddle a second boundary`). A future ticket can revisit if real-world
  bursting becomes a problem in practice.

## References

- OGC 15-078r6 § 8.2.3 — HistoricalLocation entity.
- OGC 15-078r6 § 8.2.1.1 — Thing↔Location relationship semantics.
- ADR-0008 — `Route::staNavigation` macro; this ticket is the second
  adopter (Things, Locations → HistoricalLocations).
- `src/Entities/ThingLocationPivot.php` — custom pivot.
- `src/Entities/Observers/ThingLocationPivotObserver.php` — observer.
- `src/Services/HistoricalLocationRecorder.php` — single chokepoint.
- `src/SensorThingsServiceProvider.php::registerHistoricalLocationTrigger()`
  — wiring.
- Issue: STA-004.
