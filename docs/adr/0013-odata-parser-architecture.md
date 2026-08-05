# ADR-0013 — OData query parser architecture

- Date: 2026-05-19
- Status: Accepted
- Ticket: STA-010 (delivered in three parts: STA-010a `$filter`, STA-010b `$expand`, STA-010c `$select` + `$orderby`)

## Context

The OGC SensorThings API v1.1 (OGC 15-078r6 § 9.3.3, § 9.4) prescribes a
restricted subset of OData v4 as the URL-bound query language for collection
endpoints. Up through STA-009 the package honours only `$top` and `$skip`; the
remaining four options — `$filter`, `$expand`, `$select`, `$orderby` — were
deferred to the dedicated STA-010 ticket because they share a non-trivial
parsing engine and a single concentrated SQL-injection surface (`$filter`).

The grammar is small but adversarial: every published `$filter` request
crosses the wire as untrusted user input and ends up inside an SQL query. A
correct implementation must (a) parse the OData subset losslessly into an
AST, (b) walk that AST and emit only parameter-bound Eloquent / Query Builder
calls — never string-concatenated SQL — and (c) reject anything outside the
opted-in grammar with STA-400 carrying enough context for the client to
locate the offending token.

This ADR fixes the engineering shape of the parser before any of the four
options ships, so the three sub-tickets can extend the same skeleton without
re-litigating the architecture each time.

## Decision

### Grammar approach — recursive-descent

The supported `$filter` subset is small (boolean operator precedence, six
comparison operators, three literal types, property paths) and the per-pass
overhead of a recursive-descent parser is negligible. Two alternatives were
considered and rejected:

- **PEG library (e.g. `phpegjs`, `peggy`)** — adds a code-generation step
  and a third-party runtime dependency to handle a grammar small enough that
  a hand-written walker is shorter than the generated parser. Rejected on
  RULES.md R2.1 (zero hard dependencies) grounds.
- **Hand-rolled state machine** — workable but obscures operator precedence
  in a switch-on-state shape that diverges from the OGC § 5.1.1 grammar
  presentation. Rejected because recursive-descent reads almost verbatim
  like the spec grammar.

The grammar implemented in STA-010a is:

```
expression  := orExpr
orExpr      := andExpr ('or' andExpr)*
andExpr     := notExpr ('and' notExpr)*
notExpr     := 'not' notExpr | comparison
comparison  := operand cmpOp operand
cmpOp       := 'eq' | 'ne' | 'gt' | 'ge' | 'lt' | 'le'
operand     := literal | propertyRef | '(' expression ')'
literal     := STRING | NUMBER | DATETIME | 'true' | 'false' | 'null'
propertyRef := IDENT ('/' IDENT)*
```

Precedence ascends `or < and < not < comparison`. Parentheses override
precedence. STA-010b will extend this with the navigation-property
expansion grammar (`$expand=Foo($top=10;$filter=...)`); STA-010c will reuse
the lexer for `$select` and `$orderby`.

### AST design — one class per node kind

The AST exposes a small fixed set of concrete node types:

- `Literal(type: StringT | NumberT | DateTimeT | Bool | Null, value)` —
  carries the typed PHP value plus a `raw` token for error reporting.
- `PropertyRef(segments: string[])` — segmented for future nested-path
  support; the visitor walks segments left-to-right against the entity's
  declared property map.
- `BinaryOp(op: 'eq'|'ne'|'gt'|'ge'|'lt'|'le'|'and'|'or', left, right)` —
  one binary class for all eight, discriminated by the operator string.
  Validated in the constructor so an invalid operator cannot be constructed.
- `UnaryOp(op: 'not', operand)` — single class for the only currently
  supported unary; structured for future negation-like operators.

Each node is `final readonly`, extends an abstract `Node`, and implements
`accept(NodeVisitor $v): mixed`. Discriminating on a single `Expression`
node with a string tag was considered but rejected: separate classes give
PHPStan-checkable types at every call site and let constructors fail fast
on invalid combinations (e.g. an unknown comparison operator).

### Visitor pattern — method-per-node-type, SQL injection guard at the leaf

`QueryBuilderVisitor` walks the AST and emits parameter-bound calls on a
Laravel `Illuminate\Database\Eloquent\Builder`. The visitor's contract:

- The only DB-bound surface is the comparison handler — it calls
  `$builder->where($column, $sqlOp, $value)` with `$column` resolved
  through the entity's `odataProperties()` map (column names hard-coded
  inside the entity, never user-supplied) and `$value` passed as a
  parameter to the query builder.
- **String literals never enter the SQL string.** Eloquent's `where()`
  binds the value via PDO `bindValue`; the SQL fragment Postgres receives
  is always `... where "column" = $1`.
- **Property paths never enter the SQL string by name.** The visitor maps
  the parsed `PropertyRef` segments to a known column name via the
  entity's static `odataProperties()` array. Unknown paths throw
  `ODataParseException` before any query builder call is made.
- Boolean composition uses Eloquent's nested closures
  (`$q->where(function ($q) { ... })`) so the visitor never assembles raw
  SQL fragments.

A dedicated `SecurityTest` exercises an SQL-injection-shaped payload
(`$filter=name eq '; DROP TABLE things;--'`) and asserts both (a) the
endpoint returns either 400 (parse rejection) or 200 with zero matches
(Postgres treats it as a literal) and (b) the `things` table row count is
unchanged after the request.

### Property-path validation — opt-in per entity

Each Entity declares `public static function odataProperties(): array`
returning a map from OData property name (PascalCase or camelCase per the
spec, e.g. `name`, `phenomenonTime`) to the snake_case DB column name. The
visitor checks every `PropertyRef` against this map; an unknown name
throws `ODataParseException` with `target: $filter` and the offending
position. This intentionally limits exposure: a property is filterable
only if the entity author opted it in.

For STA-010a the eight entities expose the obvious scalar fields (`id`,
`name`, `description`, `definition`, `encodingType`, `observationType`,
`phenomenonTime`, `resultTime`, `time`). Adding a column to the filter
surface is a one-line addition; removing one is a hard break documented
in the changelog.

### `$expand` depth limit

STA-010b will land an `ExpandPlanner` with a hard depth limit configurable
via `sensorthings.odata.expand_max_depth` (default `2`). Deeper requests
throw `ODataParseException` with `target: $expand`. The default `$top` on
expanded collections is `sensorthings.odata.expand_default_top`
(default `100`) — the same value as the top-level collection default.

### Operator subset shipped in v1

- STA-010a: `eq ne gt ge lt le and or not`, literals (`string`, `number`,
  `datetime`, `true`, `false`, `null`), parentheses, single-segment
  property refs. Multi-segment property refs (e.g. `Datastream/name`)
  parse but throw STA-400 until STA-010b wires `$expand` joins.
- STA-010b: `$expand=Foo,Bar`, nested `$expand=Foo($top=10;$filter=...)`,
  depth limit 2.
- STA-010c: `$select=field1,field2`, `$orderby=field asc, other desc`,
  comma-separated, no nested paths.
- Out of scope (per OGC-COMPLIANCE.md `Would` row): function calls
  (`startswith`, `endswith`, `substringof`, `geo.intersects`), arithmetic
  operators, `$compute`.

### Controller integration — `HandlesODataQuery` trait

A single trait owned by `Http/Controllers/Concerns/HandlesODataQuery.php`
applies all OData options to an Eloquent query in a fixed order
(`$filter` → `$orderby` → `$select` → pagination). Each controller's
`index()` and nested `forX()` calls
`$this->applyODataQuery($query, $request, EntityClass::class)` immediately
before paginating. The trait owns the option lifecycle so per-entity OData
code stays out of the controllers.

In STA-010a only `$filter` is wired through; `$expand`, `$select` and
`$orderby` throw STA-400 with the message `"Query option '$expand' is not
yet implemented (STA-010b)"` (and equivalents) until those tickets land.

## Consequences

Positive:

- The parser, the visitor and the per-entity opt-in property maps form a
  three-point seam that is straightforward to extend.
- SQL injection has a single chokepoint at the comparison-handler in the
  visitor; one test locks it.
- Each sub-ticket extends the AST and the trait without changing
  controllers.
- PHPStan level max catches operator misuse (an `or`-node where a
  comparison should be) at static-analysis time because the AST classes
  are typed.

Negative:

- Recursive-descent in PHP is slightly slower than a generated parser
  would be, but the per-request parse time is dominated by the database
  round-trip in any realistic workload.
- The entity-level opt-in for filterable properties means adding a new
  filterable field requires an entity edit — intentional friction;
  filterable-by-default would invite accidental exposure of internal
  columns.

Rejected alternatives (recap):

- PEG library — RULES.md R2.1 prohibits new dependencies for solvable
  problems; the grammar is small enough that the dependency cost
  outweighs the implementation cost.
- Single `Expression` node with a string tag — loses PHPStan checkable
  types at the visitor boundary; constructor invariants harder to enforce.
- Filterable-by-default — invites accidental exposure of internal
  columns (e.g. `created_at`, `updated_at`, FK columns). Opt-in keeps the
  surface visible in the entity source.

## References

- OGC 15-078r6 § 9.3.3 (Query options), § 9.4 (Server-driven paging,
  filter, expand, select, orderby semantics)
- OData v4 ABNF for the supported operator subset
- RULES.md R3.5 (no raw SQL concatenation of user input), R5 (OData
  parsing isolated under `Services/ODataParser/`), R6 (security tests
  mandatory)
- ADR-0004 (IotLinkBuilder contract — the link emission is unchanged by
  this ADR; the link builder already supports arbitrary query params)

## Subsequent revisions

### STA-010a — parens-at-primary-level grammar fix

The first STA-010a draft placed parentheses inside `operand` per a
literal reading of the OData ABNF. Live `$filter` requests like
`(name eq 'Pump 1') or (id gt 3)` and `not (id eq 1)` failed to parse
because the parser committed to a comparison shape immediately after the
closing `)`. The grammar now reads:

```
notExpr     := 'not' notExpr | primary
primary     := '(' expression ')' | comparison
comparison  := operand cmpOp operand
operand     := literal | propertyRef
```

`primary` looks for `(` first and, if present, parses a full nested
`expression`; otherwise it falls through to `comparison`. A bare property
reference or literal is now only a valid comparison operand, never a
standalone expression. Test lock:
`tests/Unit/ODataParser/ParserTest.php::'uses parentheses to override precedence'`,
`tests/Feature/ODataQuery/FilterTest.php::'respects parenthesised grouping'`,
`tests/Feature/ODataQuery/FilterTest.php::'applies the not operator'`.
Lessons-learned reference:
`lessons-learned/sta-server.md` — "OData recursive-descent grammar:
parentheses belong at the boolean level, not inside `operand`".

### STA-010b — `$expand` grammar + planner + multi-segment `$filter`

`$expand` extends the parser's surface and the visitor's role. The lexer
gains three token classes — `Semicolon` (`;` is the inner-option
separator inside `(...)`), `Equals` (`=` for option assignment), and
`DollarIdentifier` (`$top`, `$filter`, etc. as a single token). The
grammar additions:

```
expandList    := expandItem (',' expandItem)*
expandItem    := propertyPath ( '(' expandOptions ')' )?
propertyPath  := IDENT ('/' IDENT)*
expandOptions := expandOption (';' expandOption)*
expandOption  := '$filter='  filterExpr        // STA-010b
              | '$top='     INTEGER           // STA-010b
              | '$skip='    INTEGER           // STA-010b
              | '$count='   BOOLEAN           // STA-010b (parsed)
              | '$expand='  expandList        // STA-010b (nested)
              | '$select='  selectList        // applied by the planner (STA-010c nested-select)
              | '$orderby=' orderByList       // accepted; planner defers to STA-010c
```

The parser is invoked via the dedicated static factory
`Parser::parseExpand()` which returns a `list<ExpandItem>`. The `$expand`
AST does **not** implement `NodeVisitor` — `$expand` is planned (joins +
eager-loads), not interpreted as a boolean expression. The new node type
is `Ast\ExpandItem(path, options)`.

The walker is the new `Services/ODataParser/ExpandPlanner`. It:
- validates each navigation against
  `OdataExpandableEntity::odataExpandableRelations()` (sibling contract
  of `OdataFilterableEntity` introduced in STA-010a) — unknown
  navigations throw STA-400 before any Eloquent call (R5.4);
- emits `with([relation => closure])` directives where the closure
  applies the inner `$top`/`$skip`/`$filter` (the last through the same
  `QueryBuilderVisitor` chokepoint so the SQL-injection guarantee from
  R5.5 still holds);
- enforces a configurable depth limit
  (`sensorthings.odata.expand_max_depth`, default `2`). Deeper requests
  throw STA-400 naming the offending navigation;
- caps each expanded collection at
  `sensorthings.odata.expand_default_top` (default `100`) when the
  client omits the inner `$top`;
- records the top-level expanded navigation names so the resource layer
  can switch `<Rel>@iot.navigationLink` for inlined `<Rel>` payloads.

The visitor (`QueryBuilderVisitor`) is extended to handle multi-segment
property references in `$filter` (e.g. `Datastreams/name eq 'X'`) by
emitting `whereHas('datastreams', fn ($q) => ...)`. The recursion goes
through the related entity's own `propertyMap` + `navigationMap` so
deep chains compose naturally. The STA-010a "deferred to STA-010b"
error is gone; the same Eloquent parameter-binding guarantee carries
through the inner closure unchanged.

Resource emission opts in through the new
`Http/Resources/EmitsExpandedRelations` trait. The controller's
`HandlesODataQuery` trait stashes the planner's resolved set on the
inbound `Request` (the controllers are `final readonly` so the trait
cannot own mutable state); the collection / resource read it back via
`expanded(...)` to switch between `<Rel>@iot.navigationLink` and an
inlined `<Rel>` payload carrying the OGC collection envelope (or a
singleton entity payload for to-one navigations).

> **Amendment (fix/odata-expand-collection-array):** STA-010b originally
> inlined an expanded to-many navigation as the top-level collection
> envelope `{ "@iot.count": N, "value": [...] }`. This is non-conformant:
> per OGC 15-078r6 § 9.4.3 / OData JSON an inline-expanded collection is a
> **bare JSON array** (the envelope is only for the response's own
> top-level collection), and the FROST reference implementation emits a
> bare array. Spec-following clients broke on the wrapper. The trait now
> emits a bare array; inline `<Rel>@iot.count` on nested `$count=true` is
> deferred (not yet wired).

Test locks:
- `tests/Unit/ODataParser/LexerTest.php::'tokenises the $expand inner-option syntax'`
- `tests/Unit/ODataParser/ParserTest.php` — every shape (single, comma,
  nested, malformed, depth, duplicate option)
- `tests/Unit/ODataParser/ExpandPlannerTest.php` — relation resolution,
  depth limit, option application
- `tests/Unit/ODataParser/QueryBuilderVisitorTest.php::'resolves single-segment navigation property refs via whereHas'`
- `tests/Feature/ODataQuery/ExpandTest.php` — full HTTP coverage
- `tests/Feature/ODataQuery/FilterExpandIntegrationTest.php` —
  multi-segment `$filter` now lands
- `tests/Feature/ODataQuery/SecurityTest.php::'does not drop the table when a nested $expand $filter contains a DROP TABLE attack'`
  — load-bearing R5.5 lock for the nested-filter path.

### STA-010c — `$select` projector + `$orderby` planner + lexer target threading

The final two OData options of the v1 surface land here. The parser AST
gains two new node types and the controller pipeline gains a third
mid-life stage between `$expand` and paging.

Grammar additions (OGC § 9.4.4 + § 9.4.5):

```
selectList  := IDENT (',' IDENT)*
orderByList := orderByItem (',' orderByItem)*
orderByItem := IDENT ('asc' | 'desc')?
```

Both options forbid `'/'` segments — `$select=Datastream/name` and
`$orderby=Datastream/name` are rejected at parse time with STA-400 per
RULES.md R5.4. Property-path projection / sorting on related entities is
out of scope for v1 (Would-Have); supporting it would require a JOIN
emission strategy that interacts with `$expand` non-trivially.

`$select` AST node: `Ast\SelectList(properties: list<string>)`.
`$orderby` AST nodes: `Ast\OrderByItem(property, direction)` +
`Ast\OrderByList(items)`. The direction is normalised to lower-case
(`'asc'` / `'desc'`) at parse time and exposed via two class constants
on `OrderByItem` so consumers don't case-fold at every read site.

Two static entry-points on the existing `Parser`:
- `Parser::parseSelect(string $input): SelectList` — drives the lexer
  with `target: '$select'`, parses the comma-separated list, rejects
  slash segments.
- `Parser::parseOrderBy(string $input): OrderByList` — drives the lexer
  with `target: '$orderby'`, parses the comma-separated `<prop>
  [asc|desc]` pairs, defaults direction to `asc`, rejects slash
  segments + non-`asc`/`desc` direction tokens.

#### (a) `Services/ODataParser/SelectProjector`

Pure-PHP projector. Method `project(SelectList, class-string<OdataFilterableEntity>, list<string>): list<string>` returns
the OGC property names a Resource should keep when emitting. The
projector consumes the same `OdataFilterableEntity::odataProperties()`
allowlist that `$filter` and `$orderby` use — no new entity-level
interface needed.

The returned list folds in any top-level expanded navigation per OGC §
9.4.4 ("$expand implies inclusion"). A `$select=name&$expand=
Datastreams` request returns the kept list `['name', 'Datastreams']`,
and the Resource emits `name` plus the inlined `Datastreams` collection
envelope; unselected navigation links are dropped.

#### (b) `Services/ODataParser/OrderByPlanner`

Apply orderby against an Eloquent builder. Method `apply(Builder,
OrderByList, class-string<OdataFilterableEntity>): Builder`. Each item's
property is resolved through `odataProperties()`; the planner then calls
`$builder->orderBy($column, $direction)`. `$column` is the hard-coded
allowlist value (never user input); `$direction` is one of the two
literal strings validated by the parser. The
SQL-injection chokepoint is the load-bearing R5.5 invariant for
`$orderby`.

Multiple sort keys apply in declaration order — `$orderby=name asc, id
desc` produces `ORDER BY name ASC, id DESC`.

#### (c) `Http/Resources/EmitsSelectedProperties` (sibling trait)

Architectural decision per STA-010b review carryover: `$select` lives in
a SIBLING trait, NOT an extension of `EmitsExpandedRelations`. The two
traits handle orthogonal concerns — expand decides link vs inlined per
navigation; select decides include vs omit per key. Every Resource +
Collection composes both traits. The selection filter (`withSelection`)
is the last operation on the payload so the emission shape carries the
expansion decisions and then narrows to the selected keys.

Mandatory bookkeeping (`@iot.id`, `@iot.selfLink`) is always emitted
regardless of `$select` — clients cannot opt out (it's the OGC contract
shape). The trait's filter helper preserves both keys
unconditionally.

#### (d) Lexer target threading (carryover from STA-010b review)

Pre-STA-010c the Lexer always threw `ODataParseException::forFilter(...)`
regardless of which option drove tokenisation, so a `$select` /
`$orderby` lex error mis-attributed the OGC envelope's `target` field to
`$filter`. STA-010c threads a `target` constructor parameter
(default `'$filter'` for STA-010a `Parser::parse()` backward compat)
through the Lexer and propagates it via a new
`ODataParseException::forOption(target, message, position)` generic
factory. The four typed factories (`forFilter`, `forExpand`, `forSelect`,
`forOrderBy`) remain for the parser/visitor/planner callers that know
their target at compile time. `Parser::parseExpand` now constructs the
Lexer with `target: '$expand'`; the new `Parser::parseSelect` /
`parseOrderBy` use the matching strings.

#### (e) Decision: project at Resource layer (not SQL SELECT)

`$select` could project at the SQL layer via `Builder::select(['col1',
'col2'])` for marginal efficiency. We deliberately do NOT do this. Two
reasons:

1. Eloquent's `select(['col1', 'col2'])` drops the primary key from the
   row, which breaks `@iot.id` emission and downstream
   `@iot.selfLink` URL construction. Re-adding the primary key + FK
   columns to every `select()` call would re-create the allowlist at
   the SQL surface and duplicate the entity-side opt-in.

2. The mandatory OGC bookkeeping needs the primary key + the FK columns
   that drive `<Rel>@iot.navigationLink` URLs regardless of what the
   client asked for. Projecting at the Resource layer keeps the SQL
   surface untouched.

The trade-off is marginal over-fetch from Postgres on `$select`
requests. On the testbed dataset the cost is dominated by the request
round-trip in any case. If a future entity has wide columns where
over-fetch becomes measurable, the projector could be extended to also
drive a SQL projection while preserving bookkeeping columns — but the
current single-layer approach is cheaper to reason about and equally
correct on the wire.

#### Lifecycle order

`HandlesODataQuery::applyODataQuery` applies the four options in fixed
order: `$filter` → `$expand` → `$select` → `$orderby` → paging.
`$select` runs after `$expand` so the projector can fold the planner's
resolved set into the kept properties (the § 9.4.4 implication).
`$orderby` runs against the outer query only; inner expanded
collections keep their planner-driven default sort (currently
unspecified — Eloquent's natural order; the OGC spec is silent on this
case).

Controllers now use `applyDefaultOrderBy(builder, request, column)` to
preserve their default `ORDER BY id` when the client did NOT supply
`$orderby`. When the client supplies `$orderby`, the helper no-ops and
the planner-driven sort stands alone (preventing the default from
acting as a secondary key that clutters the SQL plan without changing
the result order).

`mergeODataIntoPaging` carries `$select` and `$orderby` into the OGC
`@iot.nextLink` so paginated clients keep the active options across the
collection.

Test locks:
- `tests/Unit/ODataParser/LexerTest.php::'attributes the OGC envelope target to the threaded option (STA-010c)'`
- `tests/Unit/ODataParser/SelectProjectorTest.php` — keeps the named
  scalars, OGC § 9.4.4 expand-implies-include semantics, unknown
  property rejection, nested-path rejection at parse time, empty
  rejection
- `tests/Unit/ODataParser/OrderByPlannerTest.php` — single + multi
  sort, default direction, PascalCase → snake_case via allowlist,
  unknown property + direction + nested rejection, malformed comma
  sequences, AST direction exposure
- `tests/Feature/ODataQuery/SelectTest.php` — HTTP-level on Things:
  scalar projection, bookkeeping preservation, navigation-link drop,
  combined `$select` + `$expand`, `@iot.nextLink` carry-through
- `tests/Feature/ODataQuery/OrderByTest.php` — HTTP-level on Things
  (string column) + Observations (datetime column on the
  hypertable), default direction, multi-key, composite with `$top`,
  `@iot.nextLink` carry-through
- `tests/Feature/ODataQuery/SecurityTest.php::'does not drop the table when $orderby contains a DROP TABLE attack (STA-010c)'`
  + `'does not drop the table when $select contains a DROP TABLE attack (STA-010c)'`
  — load-bearing R5.5 lock for both new options.

### Subsequent Revisions — nested `$select` inside `$expand` + `@iot.id` annotations

STA-010b parsed `$select` inside an `$expand` item but the planner rejected
it with a "not yet implemented (STA-010c)" STA-400. That deferral is now
lifted: a request like `Datastreams?$expand=Sensor($select=@iot.id,name)`
projects the expanded child to its scoped `$select`, per OGC 15-078r6
§ 9.4.3 + § 9.4.4 (matching the FROST reference implementation, which the
testbed participants use). Reported on the Geonovum testbed bug thread.

Two gaps combined in the reported query:

1. **`@iot.id` was not lexable.** The Lexer had no `@` branch, so the OGC
   control-information annotations (`@iot.id`, `@iot.selfLink`) threw
   "unexpected character" in *any* `$select` — top-level or nested. A new
   `TokenType::Annotation` is lexed (`@namespace.term`, the `.` is part of
   the lexeme) and accepted as a `$select` item by both the top-level and
   inner select parsers. `SelectProjector` treats the two annotations as
   always-valid select targets (they are emitted as mandatory bookkeeping
   regardless, so selecting one is a no-op beyond activating the projection).

2. **Nested `$select` was parse-only.** `ExpandPlanner::plan()` now resolves
   a **nested-selection tree** — `array<navName, {select, children}>` — by
   running `SelectProjector` against each expanded child entity (folding in
   that item's nested-`$expand` heads for the § 9.4.4 implication). Unknown
   nested-select properties therefore raise STA-400 synchronously at plan
   time, matching the planner's eager-failure contract. `$select` never
   touches the eager-load SQL — it is an emission-layer projection.

The tree is threaded to the emission layer through a request attribute
(`ODataRequestAttributes::EXPAND_SELECTION`, a shared holder class rather
than a trait constant). `EmitsExpandedRelations` reads the root tree for a
top-level resource and hands each inlined child its own subtree
(`nestedSelectionContext`), so projection recurses to arbitrary depth
without touching the ~40 controller/collection call sites: a child is
distinguished from a top-level resource by whether it was threaded a
subtree (`$nestedSelectionChildren !== null`).

`$orderby` inside `$expand` remains deferred — sorting an eager-loaded
collection is a separate concern and is not required by the reported bug.

Test locks:
- `tests/Unit/ODataParser/LexerTest.php` — `@iot` annotation tokenisation,
  bare-`@` rejection
- `tests/Unit/ODataParser/ParserTest.php` — `@iot.id` inside a nested
  `$select`
- `tests/Unit/ODataParser/SelectProjectorTest.php` — annotation acceptance
- `tests/Feature/ODataQuery/SelectTest.php` — top-level `$select=@iot.id`
- `tests/Feature/ODataQuery/ExpandTest.php` — nested-select projection on a
  collection + singleton, the reported outer-`$filter` + nested-`$select`
  query, nested-`$expand`-implies-select, unknown-nested-property STA-400,
  and the retained `$orderby` deferral.
