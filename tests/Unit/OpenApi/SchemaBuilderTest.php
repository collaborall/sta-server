<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Http\Resources\DatastreamResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ThingResource;
use Collaborall\TestbedSensordataServer\Services\OpenApi\OpenApiSchemaContract;
use Collaborall\TestbedSensordataServer\Services\OpenApi\SchemaBuilder;

/*
 * STA-012 — SchemaBuilder collects per-Resource OpenApiSchemaContract
 * declarations and emits the `components.schemas` block plus a generated
 * `<Name>Collection` envelope per entity. The contract approach (ADR-0015
 * Option B) keeps the schema declarations next to the emission code.
 */

it('emits one schema entry per resource plus a collection envelope', function (): void {
    $builder = new SchemaBuilder([ThingResource::class, DatastreamResource::class]);

    $schemas = $builder->build();

    expect($schemas)->toHaveKey('Thing');
    expect($schemas)->toHaveKey('ThingCollection');
    expect($schemas)->toHaveKey('Datastream');
    expect($schemas)->toHaveKey('DatastreamCollection');
});

it('emits the required fields declared by the resource verbatim', function (): void {
    $builder = new SchemaBuilder([ThingResource::class]);

    $schemas = $builder->build();

    expect($schemas['Thing']['required'])->toEqual(ThingResource::openApiSchema()['required']);
});

it('emits a collection envelope shaped per OGC § 9.3.2', function (): void {
    $builder = new SchemaBuilder([ThingResource::class]);

    $schemas = $builder->build();
    $collection = $schemas['ThingCollection'];

    expect($collection['type'])->toBe('object');
    expect($collection['required'])->toEqualCanonicalizing(['@iot.count', 'value']);
    expect($collection['properties'])->toHaveKey('@iot.count');
    expect($collection['properties'])->toHaveKey('value');
    expect($collection['properties'])->toHaveKey('@iot.nextLink');
    expect($collection['properties']['value']['items']['$ref'])
        ->toBe('#/components/schemas/Thing');
});

it('handles an empty resource list without errors', function (): void {
    $builder = new SchemaBuilder([]);

    expect($builder->build())->toBe([]);
});

it('contract-implementing class declares a stable schema name', function (): void {
    $name = ThingResource::openApiSchemaName();

    expect($name)->toBe('Thing');
    expect(ThingResource::class)->toImplement(OpenApiSchemaContract::class);
});
