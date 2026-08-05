<!-- SPDX-License-Identifier: Apache-2.0 -->
# Implementation Rules

The stable engineering invariants the package is built on. Source files
reference these by ID (e.g. `RULES.md R4.4`) in docblocks so the rationale
lives in one place. Rules are grouped by concern.

## R2 — Authentication & authorization (host-owned)

- **R2.2 — The package never gates inside controllers or FormRequests.**
  Authentication and RBAC are the host application's responsibility. The
  package exposes abstract abilities (`sta.read`, `sta.write`,
  `secrets.write`); the host binds them to Gates/policies and attaches the
  gate middleware. See `docs/integration/ant-backend/` and `host/overlay/`.
- **R2.3 — Ability names are configurable.** The `sensorthings.gates` config
  maps the abstract read/write/secrets abilities to host ability strings.

## R3 — Database & storage

- **R3.1 — Entities bind to the dedicated `pgsql_sta` connection.** No STA
  model uses the host's default connection.
- **R3.2 — Fail fast on missing Postgres extensions.** `timescaledb` and
  `postgis` are required; the boot-time / first-request extension guard
  surfaces `STA-503-EXT` rather than failing deep inside a query.
- **R3.4 — Geometry is SRID 4326 (WGS 84) throughout.** Writes validate the
  GeoJSON CRS; the PostGIS column and casts hardcode 4326.

## R4 — HTTP responses

- **R4.4 — Every error is the OGC error envelope.** `StaException` and
  framework `HttpExceptionInterface` responses under `/v1.1` render as
  `{ "error": { "code": "STA-<status>", "message": "...", "target"? } }` via
  `StaExceptionRenderer`. No Laravel `{message, errors}` shape leaks out.
- **R4.5 — Validation failures return the OGC envelope (STA-422).** Laravel's
  default validation shape is re-emitted through the envelope by
  `StaFormRequest`.
- **R4.6 — Collections paginate.** `$top`/`$skip` bound every collection; the
  envelope carries `@iot.nextLink` when a further page exists and
  `@iot.count` per the `$count` rules (see OGC-COMPLIANCE.md).

## R5 — OData query options (parser safety)

- **R5.3 — Malformed query options return STA-400.** The Lexer/Parser/visitor
  raise `ODataParseException` (STA-400) with a `target` naming the offending
  option and the 1-based position of the offending token.
- **R5.4 — Entities opt in to filter/expand/select via allowlists.** Only the
  navigation/property names an entity declares
  (`odataProperties`/`odataExpandableRelations`/`odataSelectableProperties`)
  are accepted; unknown names are STA-400.
- **R5.5 — User input never reaches the SQL surface as an identifier.** The
  order-by planner and select projector map client names to hard-coded
  column names from the entity allowlist; column names are never
  interpolated from user input. Filter values are always parameter-bound.

## R6 — Entities & access control mapping

- **R6.1 — Read/write are separate abilities.** Safe methods require
  `sta.read`, unsafe methods `sta.write` (DeviceSecret mutations require
  `secrets.write`). Enforced by the host gate middleware.
- **R6.3 — Fillable columns are listed explicitly.** No `$guarded = []`; each
  entity enumerates its OGC-defined columns in `$fillable`.
