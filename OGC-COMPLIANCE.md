<!-- SPDX-License-Identifier: Apache-2.0 -->
# OGC SensorThings API v1.1 — Conformance & Compliance

This document is the authoritative conformance matrix for the
`collaborall/testbed-sensordata-server` package (OGC 15-078r6, SensorThings
API Part 1: Sensing v1.1, plus the RQ3 tasking/device-registration extension
for the Geonovum Testbed Sensordata 2026 tender).

It records, per OGC requirement / conformance class, whether the
implementation **passes**, **partially** implements, or **fails** (does not
implement) the requirement, and documents the known deviations explicitly.

The service root (`GET /v1.1/`) advertises the conformance-class IRIs the
server claims (`serverSettings.conformance`). This file tracks which of those
the automated runner currently verifies.

- **Runner:** `php artisan sta:conformance --server=<url>` drives an HTTP
  client against a running deployment and writes an HTML report under
  `docs/conformance/`. Passing `--update-matrix` rewrites the `Latest run` +
  `Result` columns of the *Conformance matrix — testbed targets* table below
  (see `MatrixUpdater`); the `Notes` column is hand-curated and never touched.
- **OGC error envelope:** every non-2xx response carries
  `{ "error": { "code": "STA-<status>", "message": "...", "target": "..." } }`
  (rendered by `StaExceptionRenderer`). This includes framework-level 404/405/
  401 responses under `/v1.1`, which are converted to the same envelope.

## Error envelope

| Field | Meaning |
| --- | --- |
| `code` | `STA-<httpStatus>` (e.g. `STA-400`, `STA-404`, `STA-409`, `STA-422`, `STA-500-UNEXPECTED`). |
| `message` | Human-readable description. In production (`APP_DEBUG=false`) generic on the 500 path. |
| `target` | Optional — the offending field / query option / resource path. |

## Conformance matrix — testbed targets

Result legend: `pass` = fully implemented & verified; `partial` = implemented
with a documented deviation; `fail` = not implemented (documented below).

| Conformance class | Required | Latest run | Result | Notes |
| --- | --- | --- | --- | --- |
| Core / Sensing | MUST | not yet run | pass | Full CRUD for the 8 core entity sets. |
| Resource path | MUST | not yet run | pass | Entity, nested and arbitrary-depth navigation paths resolve; every advertised `@iot.navigationLink` is routed (guarded by `NavigationLinkResolutionTest`). |
| Request encoding | MUST | not yet run | pass | JSON request bodies; inline `{"@iot.id": N}` link-by-reference for Datastream FKs and Thing↔Location. |
| Response encoding | MUST | not yet run | partial | Collection envelope `{ "@iot.count"?, "value", "@iot.nextLink"? }`. See *Deviations — inline count default*. |
| Create-Update-Delete | MUST | not yet run | partial | Create/Update/PUT/DELETE implemented. DELETE of a parent with dependents returns STA-409 rather than cascading. See *Deviations — DELETE cascade*. |
| $filter (basic) | MUST | not yet run | partial | `eq/ne/gt/ge/lt/le`, `and/or/not` on scalar columns. String predicates (`substringof`, `startswith`, `endswith`, `contains`) supported on text columns. Spatial geo-functions (`geo.intersects`, `st_intersects`, `st_within`, `geo.distance`) supported on geometry columns. Arithmetic/temporal functions still deferred. See *Spatial $filter geo-functions* and *String $filter predicates*. |
| $orderby | SHOULD | not yet run | pass | Top-level `$orderby` and `$orderby` inside `$expand` (STA-010c), both allowlist-checked. |
| $select | SHOULD | not yet run | pass | Top-level and nested (inside `$expand`) projection, including `@iot.id` / `@iot.selfLink` annotations. |
| $expand | SHOULD | not yet run | pass | Nested expand with inner `$filter`/`$top`/`$skip`/`$count`/`$select`, depth-limited. |
| Batch | MAY | not yet run | fail | Batch request extension not implemented. |
| MQTT extension | MAY | not yet run | partial | Server-side MQTT publish on Task transitions (RQ3 tasking); MQTT *subscribe* / create is not implemented. |

## RQ3 extension (Geonovum tasking / device registration)

| Feature | Status | Notes |
| --- | --- | --- |
| `Thing.type` taxonomy + `ControllingConnector`/`ControlledDevices` | pass | Self-FK with `ON DELETE RESTRICT`. |
| `DeviceModels`, `Configurations`, `DeviceSecrets` | pass | CRUD + nested navigation; DeviceSecret ciphertext hidden by default. |
| `TaskingCapabilities`, `Tasks` | pass | `POST /Tasks` publishes to MQTT (`{topic_prefix}/Tasks/{taskingCapabilityId}`). |
| RQ3 navigation links | pass | Every advertised RQ3 `@iot.navigationLink` is routed and verified. |

## Supported features

### Spatial `$filter` geo-functions
Geometry is stored as `geometry(Geometry,4326)` with a GIST index on
`Locations.location` and `FeaturesOfInterest.feature`. The `$filter` grammar
(`Lexer` → `Parser` → `QueryBuilderVisitor`) implements the OGC geospatial
predicate subset (OGC 15-078r6 § 9.3.3.5) against those geometry columns:

| Function | Shape | Emitted SQL |
| --- | --- | --- |
| `geo.intersects(<geomProp>, <geoLiteral>)` | boolean predicate | `ST_Intersects(<col>, ST_GeomFromEWKT(?))` |
| `st_intersects(<geomProp>, <geoLiteral>)` | boolean predicate (alias) | `ST_Intersects(<col>, ST_GeomFromEWKT(?))` |
| `st_within(<geomProp>, <geoLiteral>)` | boolean predicate | `ST_Within(<col>, ST_GeomFromEWKT(?))` |
| `geo.distance(<geomProp>, <geoLiteral>) <op> <number>` | scalar in a comparison | `ST_DWithin(<col>::geography, ST_GeogFromText(?)::geography, ?)` for `lt`/`le`; `ST_Distance(<col>::geography, ST_GeogFromText(?)::geography) <op> ?` otherwise |

**Literal form.** The OData prefixed literal is accepted in both the bare-WKT
and the SRID-qualified extended-WKT form:

```
geography'POINT(4.9 52.3)'
geography'SRID=4326;POINT(4.9 52.3)'
geometry'POLYGON((4.8 52.3, 5.0 52.3, 5.0 52.45, 4.8 52.45, 4.8 52.3))'
```

When the `SRID=...;` prefix is omitted the SRID defaults to **4326** (the only
SRID the geometry columns store). `geography'...'` and `geometry'...'` are
accepted interchangeably; both are handed to PostGIS via
`ST_GeomFromEWKT`/`ST_GeogFromText`. Function names are case-insensitive.

**Scope & safety.** Geo-functions are only permitted on entities that expose a
geometry column (`Locations`, `FeaturesOfInterest`) and only on the properties
named in that entity's hard-coded geometry allowlist
(`OdataSpatiallyFilterableEntity::odataGeometryProperties()`). A geo-function
on a scalar property, on an entity without geometry, or with a malformed WKT
body returns **STA-400** — never a 500. The geometry column name is always
taken from the allowlist (never user input); the WKT/EWKT text and the numeric
distance are always PDO-bound `?` parameters, so no user-controlled bytes ever
reach the SQL string.

**Remaining limitations.** `geo.distance ... le N` uses the same inclusive
`ST_DWithin` call as `lt N` (the boundary-equality difference is negligible at
real-world tolerances). The scalar string functions (`tolower`, `toupper`,
`length`, `indexof`, `substring`, `concat`, `trim`), arithmetic, and temporal
(`year()`) function families remain unimplemented.

### String `$filter` predicates
The `$filter` grammar implements the OGC built-in string predicates (OGC
15-078r6 § 9.3.3.5.1). Each operand is a general string expression — a property
reference **or** a string constant — mapped to a case-sensitive SQL primitive:

| Function | Semantics | Emitted SQL |
| --- | --- | --- |
| `substringof(p0, p1)` | `p1` contains `p0` | `strpos(p1, p0) > 0` |
| `contains(p0, p1)` | `p0` contains `p1` | `strpos(p0, p1) > 0` |
| `startswith(p0, p1)` | `p0` starts with `p1` | `starts_with(p0, p1)` |
| `endswith(p0, p1)` | `p0` ends with `p1` | `right(p0, length(p1)) = p1` |

**Argument order.** Note the OData quirk: `substringof` takes the needle first
and the haystack second (`substringof('netatmo', name)`), while
`startswith`/`endswith`/`contains` take the haystack (property) first
(`startswith(name, 'net')`). Function names are case-insensitive.

**Operand generality.** Following the FROST maintainer's clarification on the
Geonovum testbed thread, there is no requirement that one operand be a constant
and the other an attribute: two constants evaluate to a boolean (an empty or
full result, not an error) and two attribute references compare column-to-column
(e.g. `substringof(name, description)` — rows whose name occurs in their
description). Only a non-string operand (number, null, geometry literal) or a
wrong argument count returns **STA-400**.

**Scope & safety.** Property columns come from the entity's hard-coded
`odataProperties()` allowlist (never user input) and constants are PDO-bound
parameters, so no user-controlled bytes reach the SQL string. `strpos` /
`starts_with` / `right` treat both operands as literal text — matching is
case-sensitive (consistent with FROST) and there is no LIKE-wildcard
interpretation, so a needle containing `%` or `_` matches literally.

### phenomenonTime interval literals
`$filter` accepts the OGC 15-078r6 § 8.2.7 ISO 8601 TimeInterval literal
(`<start>/<end>`) — e.g. `phenomenonTime eq 2026-07-15T07:44:16Z/2026-07-15T07:49:16Z`.
Because an interval's **start** instant is what the hypertable persists
(ADR-0011), the comparison is evaluated against that start. Full
interval-valued storage/matching (an `end_time` column) is a tracked
follow-up; the conformant `phenomenonTime ge <start> and phenomenonTime le <end>`
range idiom is unaffected.

## Deviations from OGC 15-078r6

### DELETE cascade (Create-Update-Delete → partial)
OGC § 10.4 requires that deleting an entity cascade-deletes its dependent
entities (e.g. deleting a Thing deletes its Datastreams and their
Observations). The foreign keys are declared `ON DELETE RESTRICT`, so a
`DELETE` of a Thing/Datastream that still has dependents returns **STA-409**
(conflict) instead of cascading. This is a deliberate safety choice for the
testbed: it prevents accidental mass-deletion of Observation history. Clients
must delete dependents bottom-up. A future revision may add transactional
cascade behind a config flag.

### Inline count default (Response encoding → partial)
OGC § 9.3.2.9 defines `$count` with a default of `false`. Historically this
implementation always emitted `@iot.count` (a convenience for clients). The
current behaviour: `@iot.count` is emitted by default **and** on
`$count=true`; an explicit `$count=false` suppresses both the `@iot.count`
member and the underlying `COUNT(*)` query — which is the expensive operation
on the Observations TimescaleDB hypertable. On the Observations endpoints the
next-link is then derived from a `LIMIT $top + 1` probe rather than a full
count. An invalid `$count` value returns STA-400.
