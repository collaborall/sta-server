<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\OpenApi;

/**
 * Merges generated structural fields with handwritten narrative fields.
 *
 * STA-012's generator owns the structural shape of `docs/openapi.yaml`
 * (paths, methods, required lists, property types, refs). Human-written
 * narrative fields — `description`, `summary`, `example`, `title`,
 * `externalDocs`, plus the top-level `info`, `servers`, `tags`, and
 * `components.parameters` blocks — survive across regenerations because
 * regenerating them from code would lose the prose Geonovum integrators
 * actually read.
 *
 * Merge policy:
 *
 *   - Structural keys (paths, components.schemas) → generator wins. Any
 *     drift between code and existing spec is overwritten.
 *   - Narrative keys at any depth → existing wins when generator did not
 *     emit a structural value at the same path. `description`/`summary`/
 *     `example`/`title` are copied through.
 *   - Top-level `info`, `servers`, `tags`, `externalDocs` → existing wins
 *     entirely (treated as narrative).
 *   - `components.parameters` → existing wins (handwritten OData option
 *     descriptions live here per STA-010b).
 */
final class SpecMerger
{
    private const array NARRATIVE_KEYS = [
        'description',
        'summary',
        'example',
        'title',
        'externalDocs',
    ];

    private const array NARRATIVE_TOP_LEVEL_BLOCKS = [
        'info',
        'servers',
        'tags',
        'externalDocs',
    ];

    /**
     * Merge the generated spec on top of the existing committed spec.
     *
     * @param array<string, mixed> $existing parsed YAML from `docs/openapi.yaml` (may be empty for fresh generation)
     * @param array<string, mixed> $generated structural fields produced by the generator
     * @return array<string, mixed>
     */
    public function merge(array $existing, array $generated): array
    {
        $result = $generated;

        // Preserve the OpenAPI metadata block + narrative top-level blocks
        // verbatim from the existing spec.
        $result['openapi'] = $existing['openapi'] ?? $generated['openapi'] ?? '3.1.0';
        foreach (self::NARRATIVE_TOP_LEVEL_BLOCKS as $block) {
            if (isset($existing[$block])) {
                $result[$block] = $existing[$block];
            }
        }

        $existingPaths = $this->arrayOrEmpty($existing['paths'] ?? null);
        $generatedPaths = $this->arrayOrEmpty($generated['paths'] ?? null);
        $result['paths'] = $this->mergePaths($existingPaths, $generatedPaths);

        $existingComponents = $this->arrayOrEmpty($existing['components'] ?? null);
        $generatedComponents = $this->arrayOrEmpty($generated['components'] ?? null);
        $result['components'] = $this->mergeComponents($existingComponents, $generatedComponents);

        return $result;
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $generated
     * @return array<string, mixed>
     */
    private function mergePaths(array $existing, array $generated): array
    {
        $merged = [];
        foreach ($generated as $path => $pathItem) {
            $existingPathItem = $this->arrayOrEmpty($existing[$path] ?? null);
            $merged[$path] = $this->mergePathItem($existingPathItem, $this->arrayOrEmpty($pathItem));
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $generated
     * @return array<string, mixed>
     */
    private function mergePathItem(array $existing, array $generated): array
    {
        $merged = $generated;
        foreach ($generated as $method => $operation) {
            if (! is_array($operation)) {
                continue;
            }
            /** @var array<string, mixed> $operation */
            $existingOperation = $this->arrayOrEmpty($existing[$method] ?? null);
            $merged[$method] = $this->overlayNarrative($existingOperation, $operation);
        }

        return $merged;
    }

    /**
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $generated
     * @return array<string, mixed>
     */
    private function mergeComponents(array $existing, array $generated): array
    {
        $merged = $generated;

        $existingSchemas = $this->arrayOrEmpty($existing['schemas'] ?? null);
        $generatedSchemas = $this->arrayOrEmpty($generated['schemas'] ?? null);

        // Preserve handwritten support schemas (GeoJsonGeometry, UnitOfMeasurement,
        // Error, Capabilities, EntitySet, *Write) that the generator does not
        // emit — they live in the committed spec only.
        $merged['schemas'] = $generatedSchemas;
        foreach ($existingSchemas as $name => $schema) {
            if (! isset($generatedSchemas[$name])) {
                $merged['schemas'][$name] = $schema;

                continue;
            }
            $merged['schemas'][$name] = $this->overlayNarrative(
                $this->arrayOrEmpty($schema),
                $this->arrayOrEmpty($generatedSchemas[$name]),
            );
        }

        // Parameters block is entirely handwritten (OData option descriptions).
        if (isset($existing['parameters'])) {
            $merged['parameters'] = $existing['parameters'];
        }

        return $merged;
    }

    /**
     * Copy narrative keys (`description`, `summary`, ...) from the
     * existing fragment onto the generated one without overwriting
     * structural keys the generator produced.
     *
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $generated
     * @return array<string, mixed>
     */
    private function overlayNarrative(array $existing, array $generated): array
    {
        $result = $generated;

        foreach (self::NARRATIVE_KEYS as $key) {
            if (! isset($result[$key]) && isset($existing[$key])) {
                $result[$key] = $existing[$key];
            }
        }

        // Recurse into properties so per-property descriptions / examples
        // survive (e.g. UnitOfMeasurement.symbol description).
        if (isset($generated['properties']) && is_array($generated['properties'])) {
            $existingProps = isset($existing['properties']) && is_array($existing['properties'])
                ? $existing['properties']
                : [];

            $mergedProps = [];
            foreach ($generated['properties'] as $propName => $propSchema) {
                if (! is_array($propSchema)) {
                    $mergedProps[$propName] = $propSchema;

                    continue;
                }
                /** @var array<string, mixed> $propSchema */
                $existingProp = isset($existingProps[$propName]) && is_array($existingProps[$propName])
                    ? $this->arrayOrEmpty($existingProps[$propName])
                    : [];
                $mergedProps[$propName] = $this->overlayNarrative($existingProp, $propSchema);
            }
            $result['properties'] = $mergedProps;
        }

        // Operation-level: parameters / responses keep their generated
        // structure but pick up narrative descriptions on each response.
        if (isset($generated['responses']) && is_array($generated['responses'])) {
            $existingResponses = isset($existing['responses']) && is_array($existing['responses'])
                ? $existing['responses']
                : [];
            $mergedResponses = [];
            foreach ($generated['responses'] as $status => $response) {
                if (! is_array($response)) {
                    $mergedResponses[$status] = $response;

                    continue;
                }
                /** @var array<string, mixed> $response */
                $existingResponse = isset($existingResponses[$status]) && is_array($existingResponses[$status])
                    ? $this->arrayOrEmpty($existingResponses[$status])
                    : [];
                $mergedResponses[$status] = $this->overlayNarrative($existingResponse, $response);
            }
            $result['responses'] = $mergedResponses;
        }

        return $result;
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
}
