<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Carbon\CarbonInterface;
use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Collaborall\TestbedSensordataServer\Services\OpenApi\OpenApiSchemaContract;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use JsonException;
use Override;
use stdClass;

/**
 * Serialises an Observation into the OGC SensorThings JSON shape.
 *
 * Implements OGC 15-078r6 § 8.2.7. The entity emits the spec-defined
 * properties (`phenomenonTime`, `resultTime`, `result`, `resultQuality`,
 * `validTime`, `parameters`) plus `@iot.id` / `@iot.selfLink` and the two
 * navigation properties `Datastream@iot.navigationLink` and
 * `FeatureOfInterest@iot.navigationLink`.
 *
 * `result` is emitted as the raw decoded JSON value — per OGC § 8.2.7 the
 * value can be a number, string, vector, complex Map, etc. The Eloquent
 * model deliberately does not cast `result`; this resource handles the
 * decode at emission time so scalar results survive unmolested.
 *
 * `validTime` is reserved for OGC § 8.2.7 future use (TimeInterval describing
 * when the observed phenomenon was valid). V1 emits `null` consistently —
 * the column is not stored. See ADR-0011 decision #3.
 *
 * @property-read Observation $resource
 */
final class ObservationResource extends JsonResource implements OpenApiSchemaContract
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    public static function openApiSchemaName(): string
    {
        return 'Observation';
    }

    /**
     * OGC 15-078r6 § 8.2.7 response shape — matches the unconditional emission
     * in {@see self::toArray()}. `result` is free-form per OMS.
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
                'phenomenonTime',
                'resultTime',
                'result',
                'resultQuality',
                'validTime',
                'parameters',
                'Datastream@iot.navigationLink',
                'FeatureOfInterest@iot.navigationLink',
            ],
            'properties' => [
                '@iot.id' => ['type' => 'integer'],
                '@iot.selfLink' => ['type' => 'string', 'format' => 'uri'],
                'phenomenonTime' => ['type' => 'string'],
                'resultTime' => ['type' => 'string', 'nullable' => true],
                'result' => [],
                'resultQuality' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                    'nullable' => true,
                ],
                'validTime' => ['type' => 'string', 'nullable' => true],
                'parameters' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                    'nullable' => true,
                ],
                'Datastream@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
                'FeatureOfInterest@iot.navigationLink' => ['type' => 'string', 'format' => 'uri'],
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
        /** @var Observation $observation */
        $observation = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = $observation->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('Observations', $id),
            'phenomenonTime' => $this->formatTime($observation->phenomenon_time),
            'resultTime' => $this->formatTimeOrNull($observation->result_time),
            'result' => $this->decodeResult($observation->getRawOriginal('result')),
            'resultQuality' => $observation->result_quality === null
                ? null
                : $this->mapShape($observation->result_quality),
            'validTime' => null,
            'parameters' => $observation->parameters === null
                ? null
                : $this->mapShape($observation->parameters),
        ];

        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'Datastream',
            fn (): string => $links->navigationLink('Observations', $id, 'Datastream'),
            fn (): ?array => $this->inlineSingleton($request, $observation, 'datastream', DatastreamResource::class),
        );

        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'FeatureOfInterest',
            fn (): string => $links->navigationLink('Observations', $id, 'FeatureOfInterest'),
            fn (): ?array => $this->inlineSingleton($request, $observation, 'featureOfInterest', FeatureOfInterestResource::class),
        );

        return $this->withSelection($payload);
    }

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

    private function formatTimeOrNull(mixed $time): ?string
    {
        if ($time === null) {
            return null;
        }

        return $this->formatTime($time);
    }

    /**
     * Decode the raw `result` column back into its native JSON value.
     *
     * The model never casts `result` (see Observation::casts()) because the
     * value can be a scalar that would be mangled by JsonObject. We pull
     * the raw column via `getRawOriginal()` and decode here, preserving the
     * full JSON value space (scalars, arrays, Maps).
     */
    private function decodeResult(mixed $raw): mixed
    {
        if ($raw === null) {
            return null;
        }

        if (! is_string($raw)) {
            return $raw;
        }

        try {
            return json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $raw;
        }
    }
}
