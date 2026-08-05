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
 * Generate the OGC SensorThings OpenAPI 3.1 spec from route + resource
 * introspection.
 *
 * Replaces the hand-maintained edit cycle on `docs/openapi.yaml`. The
 * structural shape of the document (paths, methods, response schemas,
 * required lists) is derived from the live route table and the
 * {@see OpenApiSchemaContract}
 * declarations on each Resource. Narrative fields (description, summary,
 * example, info, servers, tags, parameters block) are merged in from the
 * existing committed spec via {@see SpecMerger}.
 *
 * Implements Gate 4 of QUALITY-GATES.md — see {@see OpenApiVerifyCommand}
 * for the matching drift detector that gates CI.
 */
final class OpenApiGenerateCommand extends Command
{
    /** @var string */
    protected $signature = 'sta:openapi:generate
        {--dry-run : Print the regenerated spec to stdout instead of writing it to docs/openapi.yaml}
        {--output= : Override the output path (default: docs/openapi.yaml at the package root)}';

    /** @var string */
    protected $description = 'Regenerate docs/openapi.yaml from route + resource introspection (Quality Gate 4 source).';

    public function handle(Router $router): int
    {
        $output = $this->resolveOutputPath();
        $existing = $this->loadExisting($output);

        $prefix = $this->resolveRoutePrefix();
        $generator = new SpecGenerator($router, new SpecMerger, $prefix);
        $spec = $generator->generate($existing);

        $yaml = Yaml::dump($spec, 10, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);

        if ($this->option('dry-run') === true) {
            $this->line($yaml);

            return self::SUCCESS;
        }

        $directory = dirname($output);
        if (! is_dir($directory) && ! mkdir($directory, 0o755, true) && ! is_dir($directory)) {
            $this->components->error("Unable to create directory {$directory}");

            return self::FAILURE;
        }

        if (file_put_contents($output, $yaml) === false) {
            $this->components->error("Unable to write spec to {$output}");

            return self::FAILURE;
        }

        $this->components->info("OpenAPI spec written to {$output}");

        return self::SUCCESS;
    }

    private function resolveOutputPath(): string
    {
        $override = $this->option('output');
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

    /**
     * @return array<string, mixed>
     */
    private function loadExisting(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }

        $parsed = Yaml::parseFile($path);

        if (! is_array($parsed)) {
            return [];
        }

        /** @var array<string, mixed> $parsed */
        return $parsed;
    }
}
