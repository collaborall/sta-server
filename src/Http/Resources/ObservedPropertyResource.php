<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\OpenApi\OpenApiSchemaContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * Serialises an ObservedProperty into the OGC SensorThings JSON shape.
 *
 * Implements OGC 15-078r6 § 8.2.6. An ObservedProperty carries the
 * spec-defined properties (`name`, `definition`, `description`, `properties`)
 * plus `@iot.id` / `@iot.selfLink` control information and the
 * `Datastreams@iot.navigationLink` navigation property.
 *
 * The `Datastreams@iot.navigationLink` target currently returns STA-404 —
 * STA-005 lands the Datastream entity and the link resolves then. The link
 * is still emitted because OGC § 8.2.6 mandates its presence on every
 * ObservedProperty response (navigation properties table).
 *
 * @property-read ObservedProperty $resource
 */
final class ObservedPropertyResource extends JsonResource implements OpenApiSchemaContract
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    public static function openApiSchemaName(): string
    {
        return 'ObservedProperty';
    }

    /**
     * OGC 15-078r6 § 8.2.6 response shape — matches the unconditional emission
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
                'definition',
                'description',
                'properties',
                'Datastreams@iot.navigationLink',
            ],
            'properties' => [
                '@iot.id' => ['type' => 'integer'],
                '@iot.selfLink' => ['type' => 'string', 'format' => 'uri'],
                'name' => ['type' => 'string', 'maxLength' => 255],
                'definition' => [
                    'type' => 'string',
                    'format' => 'uri',
                    'maxLength' => 2048,
                ],
                'description' => ['type' => 'string'],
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
        /** @var ObservedProperty $observedProperty */
        $observedProperty = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = $observedProperty->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('ObservedProperties', $id),
            'name' => $observedProperty->name,
            'definition' => $observedProperty->definition,
            'description' => $observedProperty->description,
            'properties' => $this->mapShape($observedProperty->properties),
        ];

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Datastreams',
            fn (): string => $links->navigationLink('ObservedProperties', $id, 'Datastreams'),
            fn (): array => $this->inlineHasMany($request, $observedProperty, 'datastreams', DatastreamResource::class),
        );

        return $this->withSelection($payload);
    }
}
