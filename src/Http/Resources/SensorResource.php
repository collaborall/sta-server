<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\OpenApi\OpenApiSchemaContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * Serialises a Sensor into the OGC SensorThings JSON shape.
 *
 * Implements OGC 15-078r6 § 8.2.5. A Sensor carries the spec-defined
 * properties (`name`, `description`, `encodingType`, `metadata`,
 * `properties`) plus `@iot.id` / `@iot.selfLink` control information and the
 * `Datastreams@iot.navigationLink` navigation property.
 *
 * The `Datastreams@iot.navigationLink` target currently returns STA-404 —
 * STA-005 lands the Datastream entity and the link resolves then. The link
 * is still emitted because OGC § 8.2.5 mandates its presence on every
 * Sensor response (navigation properties table).
 *
 * @property-read Sensor $resource
 */
final class SensorResource extends JsonResource implements OpenApiSchemaContract
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    public static function openApiSchemaName(): string
    {
        return 'Sensor';
    }

    /**
     * OGC 15-078r6 § 8.2.5 response shape — matches the unconditional emission
     * in {@see self::toArray()}.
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
                'metadata',
                'properties',
                'Datastreams@iot.navigationLink',
            ],
            'properties' => [
                '@iot.id' => ['type' => 'integer'],
                '@iot.selfLink' => ['type' => 'string', 'format' => 'uri'],
                'name' => ['type' => 'string', 'maxLength' => 255],
                'description' => ['type' => 'string'],
                'encodingType' => [
                    'type' => 'string',
                    // reason: § 8.2.5's media-type list is non-exclusive, so we
                    // advertise the well-known values as examples, not a closed
                    // enum — any media type is accepted (discussion #10).
                    'examples' => [
                        'application/pdf',
                        'text/html',
                        'application/json',
                        'text/xml',
                    ],
                ],
                'metadata' => ['type' => 'string'],
                'properties' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                ],
                'Datastreams@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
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
        /** @var Sensor $sensor */
        $sensor = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = $sensor->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('Sensors', $id),
            'name' => $sensor->name,
            'description' => $sensor->description,
            'encodingType' => $sensor->encoding_type,
            'metadata' => $sensor->metadata,
            // reason: ADR-0006 — the OGC Map shape requires `properties` to
            // be a JSON object on the wire. Coerce empty/null to stdClass.
            'properties' => $this->mapShape($sensor->properties),
        ];

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Datastreams',
            fn (): string => $links->navigationLink('Sensors', $id, 'Datastreams'),
            fn (): array => $this->inlineHasMany($request, $sensor, 'datastreams', DatastreamResource::class),
        );

        return $this->withSelection($payload);
    }
}
