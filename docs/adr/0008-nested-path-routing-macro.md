# 8 — Nested-path routing macro `Route::staNavigation`

- Status: accepted
- Date: 2026-05-18
- Deciders: Collaborall (STA-003)

## Context

OGC SensorThings v1.1 surfaces navigation properties as sub-paths beneath
the parent entity (OGC 15-078r6 § 9.2.4):

- `GET /v1.1/Things(1)/Locations` (STA-003 — this ticket)
- `GET /v1.1/Things(1)/Datastreams` (STA-005)
- `GET /v1.1/Datastreams(7)/Observations` (STA-007)
- `GET /v1.1/Datastreams(7)/Sensor`
- `GET /v1.1/Datastreams(7)/ObservedProperty`
- `GET /v1.1/Observations(123)/Datastream`
- `GET /v1.1/Observations(123)/FeatureOfInterest`

Seven paths total. Each one is structurally identical: a parent entity set,
a parenthesised integer id, a slash, a child entity set.

ADR-0005 introduced `Route::staResource` for the six canonical entity-set
routes. Its closing note explicitly defers nested paths to a follow-up
macro. STA-003 lands the first nested path so the contract must be locked
before STA-004+ reuses it.

## Alternatives considered

1. **Raw `Route::get('Things({id})/Locations', ...)` in `routes/sta.php`.**
   Works for one path; drifts to inconsistency across seven. Route names
   would have to be invented per call (and the existing
   `RouteRegistrationTest` would catch only the ones the tester remembered
   to add).

2. **Extend `Route::staResource` to take an optional nested-config array.**
   `staResource('Things', ThingController::class, nested: ['Locations' => [LocationController::class, 'forThing']])`
   keeps everything in one call but obscures the action wiring (the nested
   action lives on a different controller from the parent). Rejected as
   a violation of the single-responsibility principle that ADR-0005's
   macro already adheres to.

3. **A second macro `Route::staNavigation` (chosen).** Mirrors the shape
   of `staResource` so adopters reason about both at the same level.

## Decision

Register `Route::staNavigation(string $fromEntitySet, string $toEntitySet,
string $controller, string $controllerMethod = 'index',
string $routeAction = 'index'): void` from
`Support\RouteMacros::register()`. Behaviour:

```php
Route::staNavigation('Things', 'Locations', LocationController::class, 'forThing', 'index');
```

emits:

| Method | URI                          | Name (with group prefix `sensorthings.`)  |
|--------|------------------------------|-------------------------------------------|
| GET    | `Things({id})/Locations`     | `sensorthings.Things.Locations.index`     |

Constraints:

- `{id}` is regex-constrained to `[0-9]+` — non-numeric ids return 404 at
  the routing layer, identical to `staResource`.
- Route name is `{From}.{To}.{action}` **without** the `sensorthings.`
  prefix; the surrounding `Route::group(['as' => 'sensorthings.'], ...)`
  in `SensorThingsServiceProvider` composes the final name. This matches
  ADR-0005's "Subsequent revisions" rule and avoids the
  `sensorthings.sensorthings.*` double-prefix bug.
- Registration is idempotent — re-registering the macro is a no-op so
  Testbench test boots remain safe.
- The macro takes **two** trailing strings: `$controllerMethod` (the PHP
  method on the controller class — `forThing`, `forDatastream`, …) and
  `$routeAction` (the logical action suffix used in the route name —
  `index` for collection paths, `show` for singleton inverse-navigation
  paths). They are decoupled because different navigation paths sharing
  one controller need distinct PHP method names, but the route name must
  follow the OGC-aligned logical action so consumers can reason in terms
  of the relation, not the implementation.
- Both default to `'index'` because nested-set lookups are the common
  case. Inverse-navigation paths (`Datastreams(7)/Thing`) will pass
  `'show'` for the `$routeAction` and whatever PHP method name the
  controller uses for the singleton lookup when STA-006 lands.

### URL-generation grammar

`Route::staResource` and `Route::staNavigation` both register URIs that
contain literal `(` and `)` characters (the OGC parenthesised-id grammar).
Laravel's `RouteUrlGenerator` percent-encodes parentheses by default
(`%28`/`%29`), which means `route('sensorthings.Things.Locations.index',
['id' => 1])` would emit `Things%281%29/Locations` instead of
`Things(1)/Locations`. We extend the generator's `$dontEncode` table once
during `SensorThingsServiceProvider::boot()` via a closure bound to
`Illuminate\Routing\UrlGenerator::class` — that is the only Laravel-stable
way to reach the protected `routeUrl()` accessor without reflection. The
extension is additive (existing entries untouched) and global to the host
app, but parentheses are not URL-reserved (RFC 3986 sub-delims) so this
does not break any non-STA routes.

For STA-003 the wiring in `routes/sta.php` is:

```php
Route::staResource('Things', ThingController::class);
Route::staResource('Locations', LocationController::class);
Route::staNavigation('Things', 'Locations', LocationController::class, 'forThing', 'index');
```

The controller action receives the parent id as a typed `int` parameter
named after the parent entity ("`$thingId`", "`$datastreamId`", …) so the
controller knows which side of the relation it is rooted in.

## Test obligation (bidirectional regression lock)

Every nested path that registers via this macro adds two assertions to
`tests/Feature/RouteRegistrationTest.php`:

```php
expect(Route::has('sensorthings.Things.Locations.index'))->toBeTrue();
expect(Route::has('sensorthings.sensorthings.Things.Locations.index'))->toBeFalse();
```

The bidirectional lock catches both the "macro forgot the prefix" and the
"macro added the prefix twice" regressions in a single test.

## Adoption checklist (for STA-005 through STA-009)

1. Add a controller action named after the relation (e.g. `forThing`,
   `forDatastream`).
2. Wire one `Route::staNavigation(...)` call in `routes/sta.php` next to
   the related `staResource(...)`.
3. Extend `RouteRegistrationTest` with the two bidirectional assertions.
4. Extend the parent entity's `Resource` to confirm the
   `<To>@iot.navigationLink` is emitted (link spelling is owned by
   `IotLinkBuilder`, ADR-0004).
5. Add a Pest feature test under `tests/Feature/<ParentSet>/Nested<ChildSet>Test.php`
   asserting the collection envelope, parent-404 path, and the named-route
   resolution.

The URI parameter is always `{id}`. When calling
`route('sensorthings.{From}.{To}.{action}', ['id' => $parentId])`, the
array key is `'id'` regardless of the controller method's parameter name
(e.g. `forThing(int $thingId)` is still resolved by `['id' => 1]`, not
`['thingId' => 1]`).

## Consequences

Positive:

- One macro defines the shape of every OGC nested path. The six future
  paths are one line each in `routes/sta.php`.
- The `RouteRegistrationTest` catches the same double-prefix regression
  for nested paths that ADR-0005's tests catch for entity-set paths.

Negative:

- The macro covers only the `EntitySet(id)/EntitySet` shape. The
  `EntitySet(id)/EntitySet(id)` form (e.g. `Things(1)/Locations(7)`) is
  **not** in scope — when it lands (likely as part of `$expand`), it gets
  its own ADR.
- Property paths (`Things(1)/name`) and `$value` paths
  (`Things(1)/name/$value`) per OGC § 9.2.4 also remain out of scope here.

## References

- OGC 15-078r6 § 9.2.4 — Resource paths, navigation properties.
- ADR-0005 — `Route::staResource` macro and the prefix-composition rule.
- `src/Support/RouteMacros.php` — implementation.
- `tests/Feature/RouteRegistrationTest.php` — bidirectional lock.
- `tests/Feature/Things/NestedLocationsTest.php` — end-to-end exercise.
- Issue: STA-003.
