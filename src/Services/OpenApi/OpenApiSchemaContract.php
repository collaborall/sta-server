<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\OpenApi;

/**
 * Contract for resources that declare their OpenAPI 3.1 response schema.
 *
 * Each `JsonResource` whose payload is part of the public OGC SensorThings
 * surface implements this contract so {@see SchemaBuilder} can introspect
 * the response shape without AST-walking `toArray()`. STA-012 chose the
 * declarative contract over `ReflectionMethod` introspection (ADR-0015):
 * the schema declarations live next to the emission code, which is the
 * right colocation, and the contract becomes a R10-style discipline
 * ("every new entity Resource declares its schema").
 *
 * Implementations return an OpenAPI 3.1 schema fragment as a PHP array;
 * the SchemaBuilder is the only consumer and never mutates the result.
 */
interface OpenApiSchemaContract
{
    /**
     * The OGC entity name (matches the response schema component name).
     *
     * Used by {@see SchemaBuilder} to key the schema component under
     * `#/components/schemas/{name}`. Must match the value used in route
     * `$ref`s elsewhere in the generated spec.
     */
    public static function openApiSchemaName(): string;

    /**
     * The OpenAPI 3.1 schema fragment for this resource's response shape.
     *
     * Returns the body of a single `components.schemas.<name>` entry —
     * `type`, `required`, `properties`. Descriptive fields
     * (`description`, `example`, `summary`) may be omitted; {@see SpecMerger}
     * preserves any human-written narrative from the committed spec.
     *
     * @return array<string, mixed>
     */
    public static function openApiSchema(): array;
}
