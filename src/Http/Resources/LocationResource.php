<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\OpenApi\OpenApiSchemaContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * Serialises a Location into the OGC SensorThings JSON shape.
 *
 * Implements OGC 15-078r6 § 8.2.2. A Location carries the spec-defined
 * properties (`name`, `description`, `encodingType`, `location`, `properties`)
 * plus the `@iot.id` / `@iot.selfLink` control information and navigation
 * links to `Things` and `HistoricalLocations`.
 *
 * Per ADR-0013 (STA-010b) navigation properties expanded via `$expand=`
 * inline as a bare child-collection array ({@see EmitsExpandedRelations}).
 *
 * @property-read Location $resource
 */
final class LocationResource extends JsonResource implements OpenApiSchemaContract
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    public static function openApiSchemaName(): string
    {
        return 'Location';
    }

    /**
     * OGC 15-078r6 § 8.2.2 response shape — matches the unconditional emission
     * in {@see self::toArray()}. The `location` member is a GeoJSON geometry
     * pinned to SRID 4326 by the FormRequest layer (ADR-0007).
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
                'encodingType',
                'location',
                'properties',
                'Things@iot.navigationLink',
                'HistoricalLocations@iot.navigationLink',
            ],
            'properties' => [
                '@iot.id' => ['type' => 'integer'],
                '@iot.selfLink' => ['type' => 'string', 'format' => 'uri'],
                'name' => ['type' => 'string', 'maxLength' => 255],
                'description' => ['type' => 'string', 'nullable' => true],
                'encodingType' => [
                    'type' => 'string',
                    // reason: non-exclusive list — advertise as example, not enum
                    // (discussion #10); `application/vnd.geo+json` is also valid.
                    'examples' => ['application/geo+json', 'application/vnd.geo+json'],
                ],
                'location' => ['$ref' => '#/components/schemas/GeoJsonGeometry'],
                'properties' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                    'nullable' => true,
                ],
                'Things@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
                'HistoricalLocations@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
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
        /** @var Location $location */
        $location = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = $location->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('Locations', $id),
            'name' => $location->name,
            'description' => $location->description,
            'encodingType' => $location->encoding_type,
            'location' => $location->location ?? new stdClass,
            'properties' => $this->mapShape($location->properties),
        ];

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Things',
            fn (): string => $links->navigationLink('Locations', $id, 'Things'),
            fn (): array => $this->inlineBelongsToMany($request, $location, 'things', ThingResource::class),
        );

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'HistoricalLocations',
            fn (): string => $links->navigationLink('Locations', $id, 'HistoricalLocations'),
            fn (): array => $this->inlineBelongsToMany($request, $location, 'historicalLocations', HistoricalLocationResource::class),
        );

        return $this->withSelection($payload);
    }
}
