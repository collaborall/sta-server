<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

/*
 * STA-012 — guard the committed `docs/openapi.yaml` against drift from the
 * code's actual route + resource shape. The structural fields of the spec
 * (paths, components.schemas required lists and properties) must match
 * what `sta:openapi:generate` produces; narrative fields (description,
 * summary, example, info, servers, parameters) are explicitly handwritten
 * and preserved by SpecMerger across regenerations.
 *
 * The mutation case below asserts the same gate in reverse: rewriting
 * the committed spec to drop a required field must make the verifier
 * exit non-zero, otherwise the gate would be a no-op.
 */

it('passes on the committed openapi.yaml', function (): void {
    $exit = $this->artisan('sta:openapi:verify')->run();

    expect($exit)->toBe(0);
});

it('reports drift when a required field is removed from a committed schema', function (): void {
    $specPath = dirname(__DIR__, 3).'/docs/openapi.yaml';
    expect(is_file($specPath))->toBeTrue();

    $parsed = Yaml::parseFile($specPath);
    expect($parsed)->toBeArray();
    /** @var array{components: array{schemas: array{Thing: array{required: list<string>}}}} $parsed */

    // Drop the first required field from Thing — the verifier must flag it.
    array_shift($parsed['components']['schemas']['Thing']['required']);

    $temp = tempnam(sys_get_temp_dir(), 'sta-openapi-drift-');
    expect($temp)->toBeString();

    try {
        file_put_contents($temp, Yaml::dump($parsed, 10, 2));
        $exit = $this->artisan('sta:openapi:verify', ['--path' => $temp])->run();
        expect($exit)->toBe(1);
    } finally {
        @unlink($temp);
    }
});
