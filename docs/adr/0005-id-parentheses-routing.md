# 5 — `EntitySet(id)` parentheses routing via the `Route::staResource` macro

- Status: accepted
- Date: 2026-05-18
- Deciders: Collaborall (STA-002)

## Context

OGC SensorThings v1.1 mandates the resource path grammar
`/v1.1/Things(1)` — parentheses-enclosed integer ids, not the more common
`/v1.1/Things/1` (OGC 15-078r6 § 9.2.3 and § 9.2.4). RULES.md R4.2 makes
this a blocking requirement.

Laravel's default `Route::resource()` produces slash-separated routes and
does not understand parentheses as id delimiters. Eight entity sets will
need identical routing in STA-002 through STA-009; getting it wrong in one
place is a conformance failure that takes a release to fix.

Alternatives considered:

1. **Raw `Route::get('Things({id})', ...)` calls in `routes/sta.php`.**
   Works (Laravel does treat parentheses as literal path characters once
   the `{id}` parameter is regex-constrained), but every entity has to
   declare six routes and the convention drifts.

2. **A custom `Router` subclass with a `staResource()` method.** Heavier:
   requires replacing the bound `router` instance, fights Laravel's
   facade, and forces test setup to do extra wiring. The benefit (typed
   call site) is small.

3. **A middleware that rewrites `EntitySet(1)` to `EntitySet/1` before
   routing.** Tempting but inverts the spec — the URL the conformance
   suite hits is now an internal alias, and `@iot.selfLink` strings have
   to be hand-built to never use the rewritten form. Rejected.

4. **Macro on Laravel's `Router` (chosen).** `Route::macro('staResource', ...)`
   wires six routes per entity with one call from `routes/sta.php`. The
   parentheses are literal characters in the URI; `{id}` is constrained
   to `[0-9]+` so non-numeric ids (e.g. `Things(abc)`) yield a 404 at the
   routing layer rather than reaching a controller that would have to
   reject them.

## Decision

Register a `Route::staResource(string $entitySet, string $controller)`
macro from `Support\RouteMacros::register()` during package boot. It
declares the canonical six routes for an OGC entity set:

| Method | URI                | Controller method |
|--------|--------------------|-------------------|
| GET    | `{Set}`            | `index`           |
| GET    | `{Set}({id})`      | `show`            |
| POST   | `{Set}`            | `store`           |
| PATCH  | `{Set}({id})`      | `update`          |
| PUT    | `{Set}({id})`      | `replace`         |
| DELETE | `{Set}({id})`      | `destroy`         |

`{id}` is constrained to `[0-9]+` on every route that uses it; ids are
always integers per the OGC spec and PostgreSQL `BIGSERIAL` columns.

Route names follow `sensorthings.{Set}.{action}` (e.g.
`sensorthings.Things.show`) so URL generation by name stays predictable.

Registration is idempotent — calling `RouteMacros::register()` twice is a
no-op. Testbench tests reset and re-boot service providers between
suites; that reset must not throw.

For STA-002, `routes/sta.php` now reads:

```php
Route::get('/', CapabilitiesController::class)->name('capabilities');
Route::staResource('Things', ThingController::class);
```

STA-003 through STA-009 each add exactly one new `Route::staResource(...)`
line.

## Consequences

Positive:

- One audited definition of "what an entity's six routes look like" for
  the entire eight-entity API. Conformance fixes touch one file.
- Non-numeric ids return 404 at the routing layer — controllers stay
  focused on entity semantics.
- The macro is callable from host-app integration code too: if a host
  wants to add a vendor entity, it reuses the same wiring.

Negative:

- Nested navigation paths (`Things(1)/Datastreams`, `Datastreams(7)/Observations`)
  are **not** covered by this macro. They need a second macro or explicit
  routes once we ship the relevant entities (STA-003+). The contract here
  is intentionally narrow.
- The literal `(` and `)` in URIs surprise developers who haven't read the
  spec. The macro source explains why; route listings (`php artisan
  route:list`) show the parentheses as part of the path.

Neutral:

- Property and `$value` endpoints (`Things(1)/name`, `Things(1)/name/$value`)
  per OGC 15-078r6 § 9.2.4 are not yet in scope and will need their own
  routing decision when implemented.

## Subsequent revisions

- 2026-05-18 (review feedback on STA-002): The macro originally hard-coded
  the `sensorthings.` prefix into each `->name()` call while the package
  service provider also set `'as' => 'sensorthings.'` on the surrounding
  route group, yielding double-prefixed names like
  `sensorthings.sensorthings.Things.show`. The macro now emits bare
  `{Set}.{action}` names and lets the group `'as'` produce the prefix.
  Macro authors no longer need to know about the group's prefix — the
  registered name is whatever the group composes around it. The contract
  `sensorthings.{Set}.{action}` is unchanged; the bug was dormant because
  no `route()` lookup existed yet.

## References

- OGC 15-078r6 § 9.2.3 — Resource path grammar.
- OGC 15-078r6 § 9.2.4 — Property and `$value` paths.
- RULES.md R4.2 — Parentheses-style id selection is required.
- `src/Support/RouteMacros.php` — implementation.
- `tests/Feature/Things/*` — exercise the macro end-to-end.
- Issue: STA-002.
