# 15 — OpenAPI spec is generated from route + resource introspection

- Status: accepted
- Date: 2026-05-20
- Deciders: Collaborall (STA-012)

## Context

Through STA-001..STA-009 the OpenAPI 3.1 document at `docs/openapi.yaml`
was hand-maintained alongside each entity's emission code. Two drift
incidents were caught during review (STA-002 and STA-003 each missed one
required field on their response schemas) and a fixture-style guard was
added in STA-018 — a Pest test that pinned the `required` arrays to
hardcoded literals.

The fixture guard works but only protects the `required` lists, not the
`properties` block, and certainly not the `paths` block. As the surface
grew through STA-005..STA-009 the maintenance cost of keeping the spec
in sync with the code outweighed the value of having a handwritten
artefact. STA-012's brief is to automate the sync so the spec is always
a function of the code.

Alternatives considered:

1. **Lint-only diff** — keep the file handwritten, add a CI step that
   asserts each `Route::get(...)` has a matching `paths.X.get` entry.
   Catches presence-of-keys drift, doesn't catch shape drift. Pinning
   shape requires a parallel data structure that already exists in the
   `JsonResource::toArray()` body.
2. **Full regeneration from code, AST-walking `toArray()` via
   `ReflectionMethod` + `nikic/php-parser`** — emit the spec from the
   resource's actual emission code. Strong fidelity guarantee, fragile
   in practice (conditional emissions, traits, helpers called from
   inside `toArray()`, dynamic key names).
3. **Full regeneration from code, declarative contract on the
   Resource** — each Resource implements an `OpenApiSchemaContract`
   that declares its own response schema as a PHP array. The generator
   reads the contract; the toArray() implementation is unchanged. The
   contract is the new R10-style discipline ("if you add a Resource,
   declare its schema").

## Decision

Adopt option 3.

- `src/Services/OpenApi/OpenApiSchemaContract` — interface with
  `openApiSchemaName(): string` and `openApiSchema(): array`. Each of
  the eight entity Resources implements it.
- `src/Services/OpenApi/SchemaBuilder` — collects per-resource contracts
  into the `components.schemas` block, generates the `<Name>Collection`
  envelope per entity from the same OGC § 9.3.2 template.
- `src/Services/OpenApi/RouteIntrospector` — walks
  `Route::getRoutes()` filtering `sensorthings.*` and emits the `paths`
  block. Singular/collection paths and singleton-navigation paths are
  distinguished by the route's URI tail.
- `src/Services/OpenApi/SpecMerger` — overlays the committed spec's
  handwritten narrative fields (`description`, `summary`, `example`,
  `title`, plus the top-level `info`, `servers`, `tags`, and
  `components.parameters` blocks) onto the generated structural
  skeleton. Structural keys are always taken from the generator;
  narrative keys survive untouched.
- Two artisan commands: `sta:openapi:generate` (regenerates the file)
  and `sta:openapi:verify` (compares committed vs generated and exits
  non-zero on drift). The verify command is QUALITY-GATES.md Gate 4.
- The pre-existing fixture test (STA-018) is retained as a thin smoke
  test pointing at the new VerifyTest; this preserves `git blame`
  continuity across the STA-018 → STA-012 evolution.

## Consequences

Positive:

- Drift between code and spec is caught at PR time, the same day it's
  introduced.
- Adding a new entity is now one declarative method call away from a
  fully regenerated spec; no separate yaml editing pass.
- The `paths` block is structurally covered (previously not even by
  the STA-018 fixture).

Negative:

- Every Resource carries an extra `openApiSchema()` method. The cost is
  ~50 lines per entity and is colocated with the emission code.
- Narrative fields (descriptions, examples) still need to be edited by
  hand in `docs/openapi.yaml`. SpecMerger preserves them across
  regenerations; structural changes to the same property may surface
  through-merge confusion if the prose is tied to a structural detail
  that changed. The migration cost from STA-018 is one-shot; future
  changes are incremental.

Neutral:

- The verifier ignores narrative fields by design. A reviewer who wants
  to gate prose changes still has to read the diff.
- The route prefix (`v1.1`) is stripped from emitted path keys because
  the OpenAPI `servers.url` already carries it. Hosts that override
  `sensorthings.route_prefix` see the new prefix reflected in
  `servers.url` after the next narrative edit; the structural diff
  catches every other consequence.

## References

- OGC 15-078r6 § 9 — resource path and request encoding
- ADR-0005 — id-parentheses routing
- ADR-0008 — nested-path routing macro
- ADR-0013 — OData parser architecture (the `EmitsSelectedProperties`
  trait that drives conditional emission)
- Epic: `epics/active/STA-012-openapi-generator.md`
- Supersedes mechanism in: `tests/Unit/OpenApiRequiredFieldsTest.php`
  (STA-018 fixture)
