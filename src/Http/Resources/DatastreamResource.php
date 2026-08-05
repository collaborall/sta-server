<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\OpenApi\OpenApiSchemaContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * Serialises a Datastream into the OGC SensorThings JSON shape.
 *
 * Implements OGC 15-078r6 § 8.2.4. A Datastream emits the spec-defined
 * properties (`name`, `description`, `unitOfMeasurement`, `observationType`,
 * `observedArea`, `phenomenonTime`, `resultTime`, `properties`) plus
 * `@iot.id` / `@iot.selfLink` control information and four navigation
 * properties: `Thing`, `Sensor`, `ObservedProperty`, `Observations`.
 *
 * Per ADR-0013 (STA-010b) navigation properties expanded via `$expand=`
 * inline as singletons (`Thing`/`Sensor`/`ObservedProperty`) or as a bare
 * child-collection array (`Observations`) — see {@see EmitsExpandedRelations}.
 *
 * @property-read Datastream $resource
 */
final class DatastreamResource extends JsonResource implements OpenApiSchemaContract
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    public static function openApiSchemaName(): string
    {
        return 'Datastream';
    }

    /**
     * OGC 15-078r6 § 8.2.4 response shape. `observedArea`, `phenomenonTime`
     * and `resultTime` are nullable per ADR-0010 (derived fields).
     *
     * @return array<string, mixed>
     */
    public static function openApiSchema(): array
    {
        return [
            'type' => 'object',
            'required' => [
                '@iot.id',
                '@iot.selfLink',
                'name',
                'description',
                'unitOfMeasurement',
                'observationType',
                'observedArea',
                'phenomenonTime',
                'resultTime',
                'properties',
                'Thing@iot.navigationLink',
                'Sensor@iot.navigationLink',
                'ObservedProperty@iot.navigationLink',
                'Observations@iot.navigationLink',
            ],
            'properties' => [
                '@iot.id' => ['type' => 'integer'],
                '@iot.selfLink' => ['type' => 'string', 'format' => 'uri'],
                'name' => ['type' => 'string', 'maxLength' => 255],
                'description' => ['type' => 'string'],
                'unitOfMeasurement' => ['$ref' => '#/components/schemas/UnitOfMeasurement'],
                'observationType' => [
                    'type' => 'string',
                    'format' => 'uri',
                    // reason: § 8.2.4's OM list is non-exclusive and the field
                    // is dropped in STA 2.0 — advertise as examples, not a
                    // closed enum (discussion #10).
                    'examples' => [
                        'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
                        'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_CategoryObservation',
                        'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_CountObservation',
                        'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_TruthObservation',
                        'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_ComplexObservation',
                    ],
                ],
                'observedArea' => [
                    'oneOf' => [
                        ['$ref' => '#/components/schemas/GeoJsonGeometry'],
                        ['type' => 'null'],
                    ],
                ],
                'phenomenonTime' => [
                    'oneOf' => [
                        ['type' => 'string'],
                        ['type' => 'null'],
                    ],
                ],
                'resultTime' => [
                    'oneOf' => [
                        ['type' => 'string'],
                        ['type' => 'null'],
                    ],
                ],
                'properties' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                ],
                'Thing@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
                'Sensor@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
                'ObservedProperty@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
                'Observations@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
            ],
        ];
    }

    private function mapShape(mixed $value): mixed
    {
        if ($value === null) {
            return new stdClass;
        }

        if (is_array($value) && $value === []) {
            return new stdClass;
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var Datastream $datastream */
        $datastream = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = $datastream->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('Datastreams', $id),
            'name' => $datastream->name,
            'description' => $datastream->description,
            'unitOfMeasurement' => $datastream->unit_of_measurement ?? new stdClass,
            'observationType' => $datastream->observation_type,
            'observedArea' => $datastream->observed_area,
            // reason: ADR-0010 Option A — phenomenonTime and resultTime
            // are derived; STA-008 will replace these with subquery results.
            'phenomenonTime' => null,
            'resultTime' => null,
            'properties' => $this->mapShape($datastream->properties),
        ];

        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'Thing',
            fn (): string => $links->navigationLink('Datastreams', $id, 'Thing'),
            fn (): ?array => $this->inlineSingleton($request, $datastream, 'thing', ThingResource::class),
        );
        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'Sensor',
            fn (): string => $links->navigationLink('Datastreams', $id, 'Sensor'),
            fn (): ?array => $this->inlineSingleton($request, $datastream, 'sensor', SensorResource::class),
        );
        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'ObservedProperty',
            fn (): string => $links->navigationLink('Datastreams', $id, 'ObservedProperty'),
            fn (): ?array => $this->inlineSingleton($request, $datastream, 'observedProperty', ObservedPropertyResource::class),
        );

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Observations',
            fn (): string => $links->navigationLink('Datastreams', $id, 'Observations'),
            fn (): array => $this->inlineHasMany($request, $datastream, 'observations', ObservationResource::class),
        );

        return $this->withSelection($payload);
    }
}
