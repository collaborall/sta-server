<?php

declare(strict_types=1);

/*
 * STA-035 + STA-037 — architecture guard for the filter-based composer
 * scripts introduced in STA-034:
 *
 *   composer test:openapi-verify   -> pest --testsuite=OpenApiVerify   (post STA-037)
 *   composer test:conformance      -> pest --filter='Conformance'
 *
 * If either targeting expression matches zero tests, Pest exits 0
 * ("No tests found.") and the corresponding CI gate disappears
 * silently. PHPUnit 11's --fail-on-empty-test-suite does NOT fire on
 * a zero-match filter (only on a literally empty suite), and Pest 3.8
 * has no --fail-on-zero-tests — both verified during STA-035 / STA-037.
 *
 * STA-035 (initial) asserted file existence only — necessary but not
 * sufficient. It caught "file deleted / moved" but not "targeting
 * expression no longer resolves." The STA-012 openapi-verify script
 * (`pest --filter='Tests\\Feature\\OpenApi\\VerifyTest'`) happened to
 * match 2 tests under real composer-shell-PCRE interpretation only
 * because the double-backslashes survive shell single-quote stripping
 * and PCRE then treats `\\F` / `\\V` as literal `\F` / `\V` — a
 * fragile coincidence that any well-meaning "tidy" pass collapsing
 * the doubles to singles would silently break (verified empirically:
 * the single-backslash form prints `INFO No tests found.` and exits
 * 0). STA-037 replaced the filter with a `<testsuite>` to remove the
 * escape-laden brittleness AND added the run-time oracle below.
 *
 * STA-037 strengthens the guard:
 *   - Read the composer-script string directly from composer.json.
 *   - Replace `@php` with PHP_BINARY (mirroring composer expansion).
 *   - Dispatch through `/bin/sh -c` so the shell performs the same
 *     word-splitting and quote-stripping composer triggers.
 *   - Append `--list-tests`; assert the printed test list is non-empty.
 *
 * This is a strictly stronger oracle than file existence: it catches
 * (a) renamed/deleted target files, (b) phpunit.xml suite removal,
 * and (c) the composer script regressing to a brittle filter shape.
 * Verified empirically against the STA-012 single-backslash filter
 * form during STA-037 implementation — the test fails immediately.
 *
 * `--list-tests` skips actual test execution (boot + discovery only),
 * so each architecture assertion is a fast one-shot bootstrap.
 */

/**
 * Execute a composer-script string the same way `composer run-script`
 * would: replace `@php` with the current PHP binary path, append
 * `--list-tests`, and dispatch through `/bin/sh -c` so that POSIX
 * word-splitting / single-quote handling apply.
 *
 * This is load-bearing: the STA-037 bug was a SHELL-quoting bug, not
 * a PHP bug. The broken filter
 *   --filter='Tests\\Feature\\OpenApi\\VerifyTest'
 * survives PHP-level proc_open intact (backslashes preserved, PCRE
 * sees them as literal-backslash escapes, regex matches). Only when
 * bash strips the single quotes does the value collapse to single
 * backslashes (`\F` undefined PCRE escape, pattern fails to compile,
 * Pest silently zero-matches). The architecture test therefore must
 * dispatch through `sh -c` to reproduce the real failure mode.
 *
 * Returns the list of test names Pest reports as available. Empty
 * array means the targeting expression matched zero tests.
 *
 * @return list<string>
 */
function sta037_runScriptListingTests(string $script): array
{
    $repoRoot = dirname(__DIR__, 2);

    // Composer expands `@php` to the current PHP binary at run time.
    // Mirror that so the test invocation matches what `composer
    // run-script` would do.
    $expanded = preg_replace('/^@php\b/', escapeshellarg(PHP_BINARY), $script);
    expect($expanded)->toBeString();

    $cmd = $expanded.' --list-tests';

    $process = proc_open(
        ['/bin/sh', '-c', $cmd],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $repoRoot
    );

    if (! is_resource($process)) {
        return [];
    }

    $stdout = stream_get_contents($pipes[1]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    // Pest prints each available test on its own line prefixed with " - ".
    // Anything else (INFO banner, blank lines, trailing period) is metadata.
    $tests = [];
    foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
        if (preg_match('/^\s*-\s+(\S.+)$/', $line, $m) === 1) {
            $tests[] = $m[1];
        }
    }

    return $tests;
}

/**
 * @return array{scripts: array<string, string>}
 */
function sta037_readComposerJson(): array
{
    $path = dirname(__DIR__, 2).'/composer.json';
    $raw = file_get_contents($path);
    expect($raw)->toBeString();
    /** @var array{scripts: array<string, string>} $decoded */
    $decoded = json_decode((string) $raw, true, flags: JSON_THROW_ON_ERROR);

    return $decoded;
}

it('composer test:openapi-verify matches at least one test', function (): void {
    $composer = sta037_readComposerJson();
    $script = $composer['scripts']['test:openapi-verify'] ?? '';
    expect($script)->not->toBe('');

    $matched = sta037_runScriptListingTests($script);

    expect($matched)
        ->not->toBeEmpty(
            'composer test:openapi-verify matched zero tests. Either the script targeting '
            .'expression (e.g. `--testsuite=OpenApiVerify`) regressed to a shape Pest cannot '
            .'resolve through the shell (the original STA-012 bug shape: a `--filter` value '
            .'whose backslashes collapse to undefined PCRE escapes after shell quote '
            .'stripping), or tests/Feature/OpenApi/VerifyTest.php was moved/renamed without '
            .'updating phpunit.xml. CI line 89 (OpenAPI drift gate) silently passes with no '
            .'tests when this regresses — see STA-037.'
        );
});

it('composer test:conformance matches at least one test', function (): void {
    $composer = sta037_readComposerJson();
    $script = $composer['scripts']['test:conformance'] ?? '';
    expect($script)->not->toBe('');

    $matched = sta037_runScriptListingTests($script);

    expect($matched)
        ->not->toBeEmpty(
            'composer test:conformance matched zero tests. Either the script targeting '
            .'expression (e.g. `--filter=Conformance`) regressed to a shape Pest cannot '
            .'resolve, or no *Test.php under a Conformance/ directory exists. CI conformance '
            .'gate silently passes with no tests when this regresses — see STA-037.'
        );
});
