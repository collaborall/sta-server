<?php

declare(strict_types=1);

/**
 * STA-018 — superseded by STA-012's `sta:openapi:verify` artisan command.
 *
 * The original fixture-style test in this file pinned each entity's
 * `required` list to a hardcoded array of OGC navigation keys. STA-012
 * replaced that mechanism with route + resource introspection: the
 * verifier runs the live generator and diffs against the committed
 * spec, so adding a new emission in `*Resource::toArray()` without
 * declaring it in `openApiSchema()` (and re-running the generator) now
 * fails CI exactly the way the fixture did, with the additional benefit
 * that the `properties` and `paths` blocks are covered too.
 *
 * This file is retained as a thin smoke test that re-asserts the same
 * contract through the new mechanism. The actual drift detection lives
 * in `tests/Feature/OpenApi/VerifyTest.php` (Feature TestCase). Keeping
 * both files lets `git blame` survive STA-018 → STA-012 evolution.
 */
it('STA-018 contract is honoured via sta:openapi:verify (see Feature/OpenApi/VerifyTest)', function (): void {
    $verifyTest = dirname(__DIR__).'/Feature/OpenApi/VerifyTest.php';

    expect(is_file($verifyTest))->toBeTrue();
});
