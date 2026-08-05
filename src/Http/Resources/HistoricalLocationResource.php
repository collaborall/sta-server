<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Carbon\CarbonInterface;
use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\OpenApi\OpenApiSchemaContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * Serialises a HistoricalLocation into the OGC SensorThings JSON shape.
 *
 * Implements OGC 15-078r6 § 8.2.3. Carries `time` and the `Thing` + `Locations`
 * navigation properties. Per § 8.2.3 it has **no** `properties` field.
 *
 * Per ADR-0013 (STA-010b) navigation properties expanded via `$expand=`
 * inline as a bare child-collection array / singleton ({@see EmitsExpandedRelations}).
 *
 * @property-read HistoricalLocation $resource
 */
final class HistoricalLocationResource extends JsonResource implements OpenApiSchemaContract
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    public static function openApiSchemaName(): string
    {
        return 'HistoricalLocation';
    }

    /**
     * OGC 15-078r6 § 8.2.3 response shape. HistoricalLocation has no
     * `properties` field per the spec — it is intentionally absent from
     * both `required` and `properties`.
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
                'time',
                'Thing@iot.navigationLink',
                'Locations@iot.navigationLink',
            ],
            'properties' => [
                '@iot.id' => ['type' => 'integer'],
                '@iot.selfLink' => ['type' => 'string', 'format' => 'uri'],
                'time' => ['type' => 'string', 'format' => 'date-time'],
                'Thing@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
                'Locations@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var HistoricalLocation $historicalLocation */
        $historicalLocation = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = $historicalLocation->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('HistoricalLocations', $id),
            'time' => $this->formatTime($historicalLocation->time),
        ];

        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'Thing',
            fn (): string => $links->navigationLink('HistoricalLocations', $id, 'Thing'),
            fn (): ?array => $this->inlineSingleton($request, $historicalLocation, 'thing', ThingResource::class),
        );

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Locations',
            fn (): string => $links->navigationLink('HistoricalLocations', $id, 'Locations'),
            fn (): array => $this->inlineBelongsToMany($request, $historicalLocation, 'locations', LocationResource::class),
        );

        return $this->withSelection($payload);
    }

    /**
     * OGC § 8.2.3 — `time` is an ISO 8601 instant.
     */
    private function formatTime(mixed $time): string
    {
        if ($time instanceof CarbonInterface) {
            return $time->toIso8601ZuluString();
        }

        if (is_string($time)) {
            return $time;
        }

        return '';
    }
}
