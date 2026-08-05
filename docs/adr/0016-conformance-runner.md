# ADR-0016 — Conformance test suite runner (`sta:conformance`)

Status: Accepted
Date: 2026-05-20
Ticket: STA-013

## Context

QUALITY-GATES.md Gate 3 mandates an OGC Compliance Test Suite (CTS) pass
for every change touching a Must-have entity. Through STA-002 to STA-010
this was done by hand — open the OGC 15-078r6 PDF, draft a curl one-liner,
diff the response against FROST, copy the result into OGC-COMPLIANCE.md.
Every ticket repeated the same shape ("FROST runtime diff" sections per
ticket), the work was time-consuming, and it produced no machine-readable
artifact a tender reviewer could consume.

The epic (STA-013) wants:

1. A single command (`php artisan sta:conformance`) that drives every
   relevant scenario against the local server and an optional FROST
   instance.
2. An HTML report that can be committed to `docs/conformance/`.
3. Idempotent updates to the conformance matrix in OGC-COMPLIANCE.md.
4. The ability to run the same tool against arbitrary STA endpoints so
   future STA implementations (or new versions of the reference server)
   can be validated with the same tool — tender-scoring adoption nicety.

## Decision

Build an **in-process scenario runner** in PHP, packaged as a Laravel
artisan command, with the following pieces:

1. **`StaClient`** — thin HTTP wrapper over Laravel's `Http::Factory`.
   Speaks the OGC URL grammar (parentheses), emits the spec Accept /
   Content-Type, returns the raw `Response` so scenarios can assert on
   4xx/5xx. A `reachable()` probe gates the FROST diff path.

2. **`ConformanceScenarioContract`** — one PHP class per OGC CTS
   conformance class. Each scenario implements `run(StaClient $sta,
   ?StaClient $oracle): ScenarioResult` and owns its own
   fixture-setup / teardown via the HTTP API. Scenarios are independent
   — no shared state — so the runner can execute them in any order.

3. **Initial scenario lineup** (9 classes, Must + Should):
   - Core / Sensing — capabilities document + entity-set GET smoke
   - Resource path — parentheses grammar + 404 semantics
   - Request encoding — JSON validation + 4xx error envelope
   - Response encoding — `@iot.*` link spellings + collection envelope
   - CUD — POST → PATCH → DELETE → 404 round-trip on Things
   - `$filter` — eq match + malformed-input 400 (mirrors STA-010a S1+S6)
   - `$expand` — Datastreams inlined + unknown-navigation 400 (S1+S8)
   - `$orderby` — name asc + unknown-property 400 (S3+S8)
   - `$select` — name projection + unknown-property 400 (S1+S7)

4. **`AbstractScenario`** carries the assertion helpers
   (`assertStatus`, `assertJsonHasKey`, `assertTrue`, …) and the
   status-rollup rule. Each assertion produces an `AssertionResult` with
   the OGC 15-078r6 section number; the HTML report surfaces the section.

5. **`HtmlReporter`** — emits one self-contained HTML file using
   Bootstrap 5 via CDN. Per-scenario cards, per-assertion table rows,
   collapsible FROST diff section. Single template, no design-system
   invention (epic risk row: "Tender scoring rewards content, not visuals").

6. **`MatrixUpdater`** — regex-based rewrite of columns 3 (Latest run)
   and 4 (Result) of the conformance matrix in `OGC-COMPLIANCE.md`.
   Idempotent: re-running with the same input is a no-op. Rows for
   conformance classes the runner does not own (e.g. `Batch`,
   `MQTT extension`) are left untouched.

7. **Command exit codes** — 0 (pass or partial), 1 (fail), 2 (server
   unreachable / report write failure).

## Alternatives considered

### A — subprocess to the Java OGC CTS

The official OGC CTS ships as a Java teamengine test suite. We could
shell out to it and harvest its XML output.

Rejected because:
- Pulls in a Java runtime as a CI dependency — violates the project's
  no-Java rule.
- Test fixtures and seed data live inside teamengine, not under our
  control. Conformance failures would be opaque ("teamengine.test.123
  failed") and hard to triage.
- We cannot extend the suite for our intentional deviations (always-on
  `@iot.count`, OGC error envelope, etc.). Documented diffs would
  always show as failures.
- Output is XML; we would still need an HTML transformer.

### B — boot the local server in-process via `php artisan serve --daemon`

Have the command start its own server process, hammer it, kill it.

Rejected because:
- Composes badly with operator-controlled environments (Sail, docker,
  deployed staging). Forcing a fresh `serve` call hides the production
  port behind a test-only one.
- Process lifecycle is fiddly on Windows — the test environment already
  runs in WSL where `serve --daemon` semantics differ from native Linux.
- The `--server` flag covers every case the in-process boot would,
  including running the suite against a fully deployed instance — a
  tender-scoring nice-to-have.

### C (chosen) — in-process scenarios driven via HTTP against an operator-managed server

- Zero new runtime dependencies.
- Reuses the existing `Http::Factory` abstraction which Laravel's test
  suite already mocks via `Http::fake()`, giving us full Pest coverage
  without spinning up a real server.
- Scenarios live in PHP, are version-controlled alongside the code they
  validate, and naturally extend as new conformance classes (Batch,
  MQTT) land.
- The same `--server` flag drives validation against other STA
  implementations (FROST-PLUS, future testbed entrants).

## Consequences

- The command requires an operator-managed running STA instance
  (`php artisan serve` or equivalent). It does not "just work" with
  zero setup — the trade-off is portability across local / staging /
  production / third-party endpoints.
- FROST diff is best-effort: the scenario records diff lines when FROST
  is reachable, skips them otherwise. STA-020 retains ownership of the
  authoritative live FROST diff capture.
- The HTML report is single-file with CDN-loaded Bootstrap. Tender
  reviewers can open it offline-after-first-load; pure-offline review
  requires inlining Bootstrap, which is a follow-up if requested.
- The matrix updater operates on a regex contract over OGC-COMPLIANCE.md.
  Renaming a conformance class header in the table will break the
  updater for that row until the regex is updated — same trade-off as
  every other text-update tool in the codebase.

## MatrixUpdater contract

The updater locates a row by its leftmost cell (verbatim conformance
class name, including dollar signs and slashes). It rewrites cells 3
and 4 only; cells 1 (class), 2 (Required), and 5 (Notes) are preserved
byte-for-byte. The cell 3 format is `YYYY-MM-DD (sta:conformance)`;
cell 4 is the status string (`pass`, `partial`, `fail`, `skipped`).

When the runner produces multiple scenarios within the same
conformance class, the updater collapses to the worst status using
`Status::worseThan()` (Fail > Partial > Skipped > Pass).

Re-running with the same scenario list produces zero bytes of diff —
asserted by `MatrixUpdaterTest::'is idempotent on repeated runs'`.

## Scenario class design

Adding a new scenario:

1. Subclass `Scenarios\AbstractScenario`.
2. Implement `name()`, `conformanceClass()`, and `runAssertions()`.
3. Optionally override `entities()` to participate in the
   `--entities=` filter.
4. Register the class in `ConformanceRunner::defaults()`.
5. Add a unit test under `tests/Unit/Conformance/Scenarios/`.

A scenario must be hermetic — it creates whatever fixtures it needs
through the HTTP API and deletes them at the end. Shared seeded data
would couple scenarios to each other and to the database state, which
defeats the runner's portability promise.

## Risk register

| Risk | Mitigation |
|---|---|
| Scenarios produce false negatives against intentional deviations | Document deviations in OGC-COMPLIANCE.md. Scenarios assert `assertStatusOneOf` for cases where two codes are spec-compliant. |
| FROST docker-compose is slow to spin up | FROST diff is opt-in via `--oracle-server=`. The CI conformance job runs nightly only. Per-PR runs stay on Pest. |
| Matrix updater drift if OGC-COMPLIANCE.md table format changes | `MatrixUpdaterTest` keeps a fixture matrix close to the real shape; rename + commit will surface the drift immediately. |

## Future work

- STA-020 retains ownership of the authoritative live FROST diff
  capture (the runner is best-effort).
- Batch + MQTT conformance classes (Could-Have) become new scenarios
  when their tickets land.
- A `--baseline=` flag could diff against a previously committed report
  for regression hunting; not in v1.
