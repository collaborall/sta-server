# ADR-0017 — PHPStan extension to rebind `$this` inside Pest closures

Status: Accepted
Date: 2026-05-20
Ticket: STA-023

## Context

Pest 3's global functions (`it`, `test`, `beforeEach`, `afterEach`,
`describe`) declare their closure argument with
`@param-closure-this PHPUnit\Framework\TestCase` — see
`vendor/pestphp/pest/src/Functions.php`. PHPStan level max enforces that
annotation literally. The project's Pest tests, however, run on a
Testbench-backed `Tests\TestCase` that extends
`Illuminate\Foundation\Testing\TestCase` and exposes the Laravel test
helpers (`getJson`, `postJson`, `patchJson`, `putJson`, `deleteJson`,
`artisan`, `assertDatabaseHas`, …). Every helper call inside a Pest
closure (461 occurrences at the time of writing) tripped `method.notFound`
because the analyser saw the closure's `$this` as bare PHPUnit.

STA-014 explored the obvious workaround — declare a stub file that
re-types Pest's globals with `@param-closure-this Tests\TestCase`. It does
not work. PHPStan parses stub files in an isolated pass that runs before
the project autoloader is consulted, and any FQN referenced from a stub
that is not already in PHPStan's symbol table emits a non-ignorable
`class.notFound` against the stub. Project classes under `paths:` are
indexed later; vendor classes that PHPStan hasn't pre-scanned for its own
rules are equally invisible. The conclusion documented in
`lessons-learned/sta-server.md` (entry "PHPStan stub files cannot
reference classes the autoloader hasn't already indexed") is that the
stub-file shortcut is dead and a proper extension is required.

The cluster sat in `phpstan-baseline.neon` as 461 occurrences of
`method.notFound` plus a cascading 488 occurrences of `method.nonObject`
that fired downstream of the `$this->artisan()->run()` chain (when
`$this->artisan()` returns "method not found", the analyser reports the
follow-on call against `mixed`).

## Decision

Implement a PHPStan extension that hooks into the
`FunctionParameterClosureThisExtension` interface and returns
`new ObjectType('Collaborall\TestbedSensordataServer\Tests\TestCase')`
for every call to `it`, `test`, `beforeEach`, `afterEach`, `describe`
that passes a closure argument. The extension runs in the Analyser layer
— after PHPStan's symbol resolution — so the project-local `Tests\TestCase`
is already in the symbol table by the time the closure body is analysed.
The stub-file failure mode does not apply.

### Wiring

```neon
# phpstan.neon
services:
    -
        class: Collaborall\TestbedSensordataServer\Support\Phpstan\PestClosureThisRebinding
        arguments:
            testCaseClass: 'Collaborall\TestbedSensordataServer\Tests\TestCase'
        tags:
            - phpstan.functionParameterClosureThisExtension
```

### Why a single configured TestCase, not per-path

The repo's `tests/Pest.php` binds `Tests\TestCase` to `Feature/` and
`Tests\Unit\UnitTestCase` to the bulk of `Unit/` (STA-015). The extension
unconditionally returns `Tests\TestCase` regardless of the test path
because:

1. `Tests\TestCase` extends Orchestra Testbench's TestCase, which extends
   `Illuminate\Foundation\Testing\TestCase`, which extends
   `PHPUnit\Framework\TestCase`. Any helper available on a Unit test
   (`assertTrue`, `assertSame`, etc.) is therefore also available on the
   Feature class.
2. `UnitTestCase` defines no methods of its own — it exists purely to
   skip the Testbench bootstrap at runtime. The analyser sees the same
   PHPUnit base whether `$this` is `Tests\TestCase` or `UnitTestCase`, so
   the choice does not affect which calls resolve.
3. Picking the wider type means a Unit test that accidentally calls
   `$this->getJson()` will not be flagged by the analyser. We trust the
   test failure at runtime ("Method not found on UnitTestCase") to surface
   that. Pattern lock from STA-015: any test that *needs* the wider base
   is opted into `uses(TestCase::class)` in `Pest.php`, so the static
   analyser running against the wider type is consistent with the actual
   binding.

### Why a constructor argument, not a hard-coded FQN

PHPStan's `parametersSchema` is strict — adding a top-level
`parameters.sta.testCase` key requires a schema extension. The Nette DI
service tag accepts arbitrary scalar constructor arguments out of the
box. Passing the TestCase FQN via `arguments:` keeps the extension
project-agnostic and open-sourceable later: any Laravel + Pest project
swaps the one string and re-tags the service.

### Why a defensive `hasClass()` check

If the configured FQN cannot be resolved (typo, vendor not installed,
wrong namespace) the extension returns `null` from
`getClosureThisTypeFromFunctionCall()` and yields control back to
PHPStan's own resolution. Returning an `ObjectType` for a non-existent
class would propagate `class.notFound` across every closure body and
mask the real configuration mistake.

## Consequences

- The baseline drained from **1341 occurrences (603 entries)** to
  **386 occurrences (191 entries)** in a single regeneration — a 955
  drop. Cluster #3 (`method.notFound`) is fully drained from 461 to
  zero. Cluster #2 (`method.nonObject`) drained from 488 to 5 as a
  knock-on effect: most of those entries were downstream of the
  `$this->artisan()` / `$this->getJson()` chain where the head call was
  the original `method.notFound` and the analyser propagated `mixed`
  through the rest of the chain.
- `src/` is unaffected — the extension only kicks in on calls to Pest's
  globals, which never appear under `src/`. PHPStan on `src/` alone
  continues to report zero errors.
- The extension is reusable: a small Pest-and-Laravel template repo
  could pick it up wholesale. Open-sourcing is deferred until after the
  testbed delivery per STA-023's "out of scope" note.

## Alternatives considered

1. **Stub file re-declaring Pest's globals.** Failed at PHPStan's
   stub-parsing pass (lessons-learned 2026-05-20). Rejected.
2. **Inline `@var Tests\TestCase $this`** at the top of every closure.
   Would scatter the workaround across 71 feature files and trip
   `varTag.nativeType` (the PHPDoc cannot widen the type the analyser
   has already pinned via `@param-closure-this`). Rejected.
3. **Disable level max in `tests/` or selectively lower the rule.**
   Disables far more than the one issue and breaks the goal of catching
   real bugs in tests. Rejected.
4. **Override Pest's source.** Composer cannot patch vendor without a
   maintainer-blessed mechanism, and the OGC tender wants zero forked
   dependencies. Rejected.

## References

- `src/Support/Phpstan/PestClosureThisRebinding.php`
- `tests/Unit/Support/Phpstan/PestClosureThisRebindingTest.php`
- `phpstan.neon`
- Lessons-learned 2026-05-20 ("PHPStan stub files cannot reference
  classes the autoloader hasn't already indexed")
- PHPStan docs:
  https://phpstan.org/developing-extensions/parameter-closure-this-extensions
- STA-023 epic
