<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\OpenApi\OpenApiSchemaContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;
use stdClass;

/**
 * Serialises a FeatureOfInterest into the OGC SensorThings JSON shape.
 *
 * Implements OGC 15-078r6 § 8.2.8. The entity carries the spec-defined
 * properties (`name`, `description`, `encodingType`, `feature`,
 * `properties`) plus the `@iot.id` / `@iot.selfLink` control information
 * and the `Observations@iot.navigationLink` for the inverse relation.
 *
 * The `Observations@iot.navigationLink` target currently returns
 * STA-404 — STA-008 lands the Observation entity that closes the loop.
 * The link is still emitted because the spec mandates its presence on
 * every FeatureOfInterest response (§ 8.2.8 navigation properties table).
 *
 * @property-read FeatureOfInterest $resource
 */
final class FeatureOfInterestResource extends JsonResource implements OpenApiSchemaContract
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    public static function openApiSchemaName(): string
    {
        return 'FeatureOfInterest';
    }

    /**
     * OGC 15-078r6 § 8.2.8 response shape — matches the unconditional emission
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
                'feature',
                'properties',
                'Observations@iot.navigationLink',
            ],
            'properties' => [
                '@iot.id' => ['type' => 'integer'],
                '@iot.selfLink' => ['type' => 'string', 'format' => 'uri'],
                'name' => ['type' => 'string', 'maxLength' => 255],
                'description' => ['type' => 'string'],
                'encodingType' => [
                    'type' => 'string',
                    // reason: non-exclusive list — advertise as example, not enum
                    // (discussion #10); `application/vnd.geo+json` is also valid.
                    'examples' => ['application/geo+json', 'application/vnd.geo+json'],
                ],
                'feature' => ['$ref' => '#/components/schemas/GeoJsonGeometry'],
                'properties' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                ],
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
        /** @var FeatureOfInterest $foi */
        $foi = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = $foi->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('FeaturesOfInterest', $id),
            'name' => $foi->name,
            'description' => $foi->description,
            'encodingType' => $foi->encoding_type,
            'feature' => $foi->feature ?? new stdClass,
            'properties' => $this->mapShape($foi->properties),
        ];

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Observations',
            fn (): string => $links->navigationLink('FeaturesOfInterest', $id, 'Observations'),
            fn (): array => $this->inlineHasMany($request, $foi, 'observations', ObservationResource::class),
        );

        return $this->withSelection($payload);
    }
}
