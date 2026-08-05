# Lessons learned

Appended during implementation. Operators and future contributors should
add to the bottom; do not edit historical entries.

## 2026-07 — `unitOfMeasurement` validation was stricter than OGC 18-088

### The standard constrains the object, not its sub-keys

OGC 18-088 (SensorThings v1.1) Table 10 gives `unitOfMeasurement` a
multiplicity of **"One (mandatory)"** and a data type of `JSON Object`
"containing three key-value pairs" (`name`, `symbol`, `definition`). It
assigns **no individual cardinality** to those three sub-keys — they exist
only in the prose. The single hard, normative (`SHALL`) rule about their
values is the Table-10 note:

> *"When a Datastream does not have a unit of measurement (e.g., a
> `OM_TruthObservation` type), the corresponding unitOfMeasurement
> properties SHALL have null values."*

(The same rule appears for complex-result elements further down the spec.)

We had validated each sub-key as `['required', 'string']`. That is
**stricter than the standard** and, for a unitless Datastream (boolean / PIR
/ truth-observation streams), it directly **violates the `SHALL`** — the
values must be allowed to be `null`, and we returned `STA-422 "The unit of
measurement.symbol field is required."` A Geonovum testbed participant hit
this creating passive-infrared datastreams.

### What we changed

Validate the *value shape*, not presence:

- The object stays mandatory: `unitOfMeasurement => ['present', 'array']`.
  `present` (not `required`) so an empty object `{}` is accepted but a
  fully-absent object still fails — Laravel's `required` rejects an empty
  array and would wrongly block `{}`.
- Each sub-key becomes `['nullable', 'string']` — explicit `null`, empty
  string, or an omitted key are all accepted.
- The `NormalisesUnitOfMeasurement` FormRequest trait backfills the three
  keys to `null` **before validation**, so the stored and emitted Map always
  carries the canonical three-key shape regardless of what the client sent.
  It must run before validation, not in the controller: Laravel's
  `validated()` silently drops an *empty* nested array, so a bare
  `"unitOfMeasurement": {}` would otherwise never reach the controller and
  hit the column's NOT NULL constraint.

### Why lenient, not strict

The FROST reference server accepts empty `{}`, all-null, empty-string, and
missing-key variants and fills in the blanks. The SWG maintainer confirmed
on the testbed thread that `null` is allowed for any of the keys and that
FROST's fill-in behaviour is intentional. Since the standard is silent on
sub-key presence, matching FROST maximises interoperability and violates no
`SHALL`. General rule for OGC entity validation here: **enforce what the
spec's multiplicity column and `SHALL`/`SHOULD` notes state — do not invent
per-sub-field presence requirements that the standard leaves open.**

This is the same class of over-strict validation as the earlier
nested-`$select` / `@iot.id` lexer fix.

## 2026-07 — Pint and Rector disagree about docblock-only class references

### The deadlock

A class referenced **only** from a docblock `{@see Foo}` — never in a type
hint, `new`, or `instanceof` — puts the two style gates in direct conflict:

- Rector runs with `->withImportNames(removeUnusedImports: true)`. It does
  not treat a `{@see}` tag as usage, so it deletes the `use` statement and
  the dry run exits 2.
- Pint runs `fully_qualified_strict_types` (Laravel preset) together with
  `global_namespace_import.import_classes`. Write the tag fully-qualified
  instead and Pint shortens it and adds the `use` statement straight back.

Both jobs are steps of the same `Pint + PHPStan + Rector` workflow job, so
whichever you satisfy, the other fails on the very next run.

### The convention

**Bare short name in the `{@see}` tag, no `use` statement.** Pint only
shortens fully-qualified names; it never expands a short one into an
import, and Rector has nothing left to remove. This is what the rest of
the codebase already does — see `ConnectorProxyException`, which refers to
`{@see ConnectorProxyController}` without importing it.

The short name is not resolvable by a strict PSR-5 reader, but PhpStorm and
VS Code both resolve it against the current namespace and then the global
one, so IDE navigation still works. PHPStan does not analyse `{@see}`
targets at all, so nothing is lost there either.

Caught when the `SensorMetadata` cast landed with imports used only by its
class-level docblock.
