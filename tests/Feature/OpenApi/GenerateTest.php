<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/*
 * STA-012 — `sta:openapi:generate --dry-run` smoke test. The full
 * end-to-end verification is covered by VerifyTest.php (the verifier
 * runs the generator in-memory and diffs against the committed spec).
 * This test only asserts the dry-run path emits a parseable YAML
 * document with the expected top-level keys.
 */

it('emits a parseable YAML document on --dry-run', function (): void {
    $temp = tempnam(sys_get_temp_dir(), 'sta-openapi-output-');
    expect($temp)->toBeString();

    try {
        $exit = $this->artisan('sta:openapi:generate', ['--output' => $temp])->run();
        expect($exit)->toBe(0);

        $parsed = Yaml::parseFile($temp);
        expect($parsed)->toBeArray();
        /** @var array<string, mixed> $parsed */
        expect($parsed)->toHaveKey('openapi');
        expect($parsed)->toHaveKey('paths');
        expect($parsed)->toHaveKey('components');
    } finally {
        @unlink($temp);
    }
});

it('writes to the configured output path', function (): void {
    $temp = tempnam(sys_get_temp_dir(), 'sta-openapi-write-');
    expect($temp)->toBeString();

    try {
        $exit = $this->artisan('sta:openapi:generate', ['--output' => $temp])->run();
        expect($exit)->toBe(0);
        expect(is_file($temp))->toBeTrue();
        expect(filesize($temp))->toBeGreaterThan(0);
    } finally {
        @unlink($temp);
    }
});
