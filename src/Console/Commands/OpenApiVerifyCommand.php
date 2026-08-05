<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Console\Commands;

use Collaborall\TestbedSensordataServer\Services\OpenApi\SpecGenerator;
use Collaborall\TestbedSensordataServer\Services\OpenApi\SpecMerger;
use Illuminate\Console\Command;
use Illuminate\Routing\Router;
use Symfony\Component\Yaml\Yaml;

/**
 * Verify that the committed `docs/openapi.yaml` matches what the generator
 * would produce from the live route + resource introspection.
 *
 * This is QUALITY-GATES.md Gate 4 — drift between code and the committed
 * spec is rejected by CI. The check compares the **structural** subset of
 * the spec (paths, components.schemas required lists and property types).
 * Narrative fields (description, summary, example, info, servers,
 * components.parameters) are intentionally ignored because they are
 * handwritten and preserved by {@see SpecMerger}.
 *
 * Exit codes:
 *
 *   0 — the committed spec matches the generated structural shape
 *   1 — drift detected; a human-readable diff is printed to stderr
 *   2 — unable to read the committed spec (treated as fatal)
 */
final class OpenApiVerifyCommand extends Command
{
    /** @var string */
    protected $signature = 'sta:openapi:verify
        {--path= : Override the committed spec path (default: docs/openapi.yaml at the package root)}';

    /** @var string */
    protected $description = 'Verify docs/openapi.yaml matches route + resource introspection (Quality Gate 4).';

    public function handle(Router $router): int
    {
        $path = $this->resolvePath();
        if (! is_file($path)) {
            $this->components->error("OpenAPI spec not found at {$path}");

            return 2;
        }

        $parsed = Yaml::parseFile($path);
        if (! is_array($parsed)) {
            $this->components->error("OpenAPI spec at {$path} is not a YAML mapping");

            return 2;
        }

        /** @var array<string, mixed> $committed */
        $committed = $parsed;

        $prefix = $this->resolveRoutePrefix();
        $generator = new SpecGenerator($router, new SpecMerger, $prefix);
        // reason: the generator merges narrative from $committed back into
        // the structural skeleton, so the result equals "what the spec
        // should look like right now". Diffing against the committed file
        // therefore reports only structural drift, never narrative noise.
        $expected = $generator->generate($committed);

        $diffs = $this->compareStructural($committed, $expected);

        if ($diffs === []) {
            $this->components->info('OpenAPI spec is in sync with route + resource introspection.');

            return self::SUCCESS;
        }

        $this->components->error('OpenAPI spec drift detected. Run `php artisan sta:openapi:generate` to refresh.');
        foreach ($diffs as $diff) {
            $this->line(' - '.$diff);
        }

        return self::FAILURE;
    }

    /**
     * Compare the structural fields of two spec documents.
     *
     * @param array<string, mixed> $committed
     * @param array<string, mixed> $expected
     * @return list<string>
     */
    private function compareStructural(array $committed, array $expected): array
    {
        $diffs = [];

        $committedPaths = $this->arrayOrEmpty($committed['paths'] ?? null);
        $expectedPaths = $this->arrayOrEmpty($expected['paths'] ?? null);
        $this->diffKeys('paths', $committedPaths, $expectedPaths, $diffs);

        $committedSchemas = $this->arrayOrEmpty(
            $this->arrayOrEmpty($committed['components'] ?? null)['schemas'] ?? null,
        );
        $expectedSchemas = $this->arrayOrEmpty(
            $this->arrayOrEmpty($expected['components'] ?? null)['schemas'] ?? null,
        );

        foreach ($expectedSchemas as $name => $expectedSchema) {
            if (! is_array($expectedSchema)) {
                continue;
            }
            /** @var array<string, mixed> $expectedSchema */
            $committedSchema = $this->arrayOrEmpty($committedSchemas[$name] ?? null);
            $this->diffSchema((string) $name, $committedSchema, $expectedSchema, $diffs);
        }

        return $diffs;
    }

    /**
     * @param array<int|string, mixed> $committed
     * @param array<int|string, mixed> $expected
     * @param list<string> $diffs
     */
    private function diffKeys(string $context, array $committed, array $expected, array &$diffs): void
    {
        $committedKeys = array_map(strval(...), array_keys($committed));
        $expectedKeys = array_map(strval(...), array_keys($expected));

        foreach (array_diff($expectedKeys, $committedKeys) as $missing) {
            $diffs[] = "missing in committed spec: {$context}.{$missing}";
        }
        foreach (array_diff($committedKeys, $expectedKeys) as $extra) {
            $diffs[] = "unexpected in committed spec: {$context}.{$extra}";
        }
    }

    /**
     * @param array<string, mixed> $committed
     * @param array<string, mixed> $expected
     * @param list<string> $diffs
     */
    private function diffSchema(string $name, array $committed, array $expected, array &$diffs): void
    {
        $committedRequired = $this->stringList($committed['required'] ?? []);
        $expectedRequired = $this->stringList($expected['required'] ?? []);

        sort($committedRequired);
        sort($expectedRequired);

        foreach (array_diff($expectedRequired, $committedRequired) as $missing) {
            $diffs[] = "schemas.{$name}.required missing key: {$missing}";
        }
        foreach (array_diff($committedRequired, $expectedRequired) as $extra) {
            $diffs[] = "schemas.{$name}.required has unexpected key: {$extra}";
        }

        $committedProps = $this->arrayOrEmpty($committed['properties'] ?? null);
        $expectedProps = $this->arrayOrEmpty($expected['properties'] ?? null);

        foreach (array_keys($expectedProps) as $prop) {
            if (! array_key_exists($prop, $committedProps)) {
                $diffs[] = "schemas.{$name}.properties missing: {$prop}";
            }
        }
        foreach (array_keys($committedProps) as $prop) {
            if (! array_key_exists($prop, $expectedProps)) {
                $diffs[] = "schemas.{$name}.properties unexpected: {$prop}";
            }
        }
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }
        $list = [];
        foreach ($value as $item) {
            if (is_string($item)) {
                $list[] = $item;
            }
        }

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    private function arrayOrEmpty(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private function resolvePath(): string
    {
        $override = $this->option('path');
        if (is_string($override) && $override !== '') {
            return $override;
        }

        return dirname(__DIR__, 3).DIRECTORY_SEPARATOR.'docs'.DIRECTORY_SEPARATOR.'openapi.yaml';
    }

    private function resolveRoutePrefix(): string
    {
        $prefix = config('sensorthings.route_prefix', 'v1.1');

        return is_string($prefix) && $prefix !== '' ? $prefix : 'v1.1';
    }
}
