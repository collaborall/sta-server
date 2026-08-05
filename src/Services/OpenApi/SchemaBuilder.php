<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\OpenApi;

/**
 * Collects the OpenAPI 3.1 response schemas declared by the entity Resources.
 *
 * Each Resource that implements {@see OpenApiSchemaContract} contributes one
 * `components.schemas.<name>` entry plus a generated `<name>Collection`
 * envelope keyed off the same name. STA-012 chose the declarative contract
 * over `ReflectionMethod` AST-walking (ADR-0015) because the schema sits
 * next to the emission code and behaves like an R10-style discipline.
 *
 * The builder is pure: no I/O, no container access, no side effects. The
 * verify command runs it in-memory and the generate command writes its
 * output to disk via {@see SpecMerger}.
 */
final readonly class SchemaBuilder
{
    /**
     * @param list<class-string<OpenApiSchemaContract>> $resources
     */
    public function __construct(private array $resources) {}

    /**
     * Build the `components.schemas` block for the configured Resources.
     *
     * Returns an associative array `<schemaName> => <schemaFragment>`. Each
     * Resource contributes:
     *
     *   - `<Name>`           — its declared response schema
     *   - `<Name>Collection` — the OGC collection envelope wrapping `<Name>`
     *
     * Schema names follow the OGC entity names returned by
     * {@see OpenApiSchemaContract::openApiSchemaName()}.
     *
     * @return array<string, array<string, mixed>>
     */
    public function build(): array
    {
        $schemas = [];

        foreach ($this->resources as $resource) {
            $name = $resource::openApiSchemaName();
            $schemas[$name] = $resource::openApiSchema();
            $schemas[$name.'Collection'] = $this->collectionEnvelope($name);
        }

        return $schemas;
    }

    /**
     * OGC § 9.3.2 collection envelope. Mandatory `@iot.count` + `value`
     * array of the named entity, optional `@iot.nextLink` when a next page
     * exists. The shape is identical across every entity set.
     *
     * @return array<string, mixed>
     */
    private function collectionEnvelope(string $entityName): array
    {
        return [
            'type' => 'object',
            'required' => ['@iot.count', 'value'],
            'properties' => [
                '@iot.count' => [
                    'type' => 'integer',
                    'minimum' => 0,
                ],
                'value' => [
                    'type' => 'array',
                    'items' => ['$ref' => '#/components/schemas/'.$entityName],
                ],
                '@iot.nextLink' => [
                    'type' => 'string',
                    'format' => 'uri',
                ],
            ],
        ];
    }
}
