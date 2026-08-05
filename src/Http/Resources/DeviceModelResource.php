<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\DeviceModel;
use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;
use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use JsonException;
use Override;
use stdClass;

/**
 * Serialises a DeviceModel into the RQ3 JSON shape — see
 * references/RQ3-SPEC.md §1.2.
 *
 * Reproduces the wire format previously emitted by
 * {@see ShapesRq3Entities::shapeDeviceModel()},
 * but routes the `Sensors`, `CompatibleConnectorModels` and `Configurations`
 * navigation properties through {@see EmitsExpandedRelations} so a client
 * `$expand=` inlines them instead of emitting a bare
 * `<Rel>@iot.navigationLink`.
 *
 * @property-read DeviceModel $resource
 */
final class DeviceModelResource extends JsonResource
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var DeviceModel $model */
        $model = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = (int) $model->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('DeviceModels', $id),
            'name' => $model->name,
            'description' => $model->description,
            'configSchema' => $model->config_schema ?? new stdClass,
            'decoderRef' => $model->decoder_ref,
            'properties' => $model->properties ?? new stdClass,
        ];

        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Sensors',
            fn (): string => $links->navigationLink('DeviceModels', $id, 'Sensors'),
            fn (): array => $this->inlineModelSensors($request, $model),
        );
        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'CompatibleConnectorModels',
            fn (): string => $links->navigationLink('DeviceModels', $id, 'CompatibleConnectorModels'),
            fn (): array => $this->inlineBelongsToMany($request, $model, 'compatibleConnectorModels', self::class),
        );
        $payload = $this->emitNavigationOrExpanded(
            $payload,
            'Configurations',
            fn (): string => $links->navigationLink('DeviceModels', $id, 'Configurations'),
            fn (): array => $this->inlineHasMany($request, $model, 'configurations', ConfigurationResource::class),
        );

        return $this->withSelection($payload);
    }

    /**
     * Inline the model's Sensors enriched with the per-model pivot data the
     * connector's OnboardDevice handler needs to materialise Datastreams.
     *
     * `DeviceModel::sensors()` is `belongsToMany(...)->withPivot([...])`, so
     * each loaded Sensor carries its `device_model_sensors` row on
     * `$sensor->pivot`. We fold that row plus the resolved ObservedProperty
     * into the Sensor's own OGC shape under the exact keys the connector
     * reads:
     *  - `@iot.id` stays the Sensor's id (NOT the pivot id);
     *  - `unit_of_measurement` (snake_case) is the pivot's jsonb column;
     *  - `name_template` (snake_case) is the pivot column (may be null);
     *  - `ObservedProperty` is the inline entity resolved from the pivot's
     *    `observed_property_id` (or `null` when it no longer exists).
     *
     * Guards on the relation being loaded — same contract as the
     * {@see EmitsExpandedRelations} inline helpers.
     *
     * @return list<array<string, mixed>>
     */
    private function inlineModelSensors(Request $request, DeviceModel $model): array
    {
        if (! $model->relationLoaded('sensors')) {
            return [];
        }

        /** @var Collection<int, Sensor> $sensors */
        $sensors = $model->getRelation('sensors');

        $items = [];
        foreach ($sensors as $sensor) {
            $base = new SensorResource($sensor)->toArray($request);

            $pivot = $sensor->getRelation('pivot');

            $base['unit_of_measurement'] = $pivot instanceof Pivot
                ? $this->pivotUnitOfMeasurement($pivot->getAttribute('unit_of_measurement'))
                : new stdClass;
            $base['name_template'] = $pivot instanceof Pivot
                ? $pivot->getAttribute('name_template')
                : null;
            $base['ObservedProperty'] = $pivot instanceof Pivot
                ? $this->resolveObservedProperty($request, $pivot->getAttribute('observed_property_id'))
                : null;

            $items[] = $base;
        }

        return $items;
    }

    /**
     * Resolve the pivot's `unit_of_measurement` to a JSON object value.
     *
     * The `device_model_sensors.unit_of_measurement` column is jsonb. Read
     * through the generic BelongsToMany pivot it is NOT cast (the
     * {@see DeviceModelSensor}
     * cast only applies to the first-class model), so it arrives as a raw
     * JSON string. Decode it so it serialises as a JSON object, not a
     * string the connector would have to parse a second time.
     */
    private function pivotUnitOfMeasurement(mixed $raw): mixed
    {
        if (is_array($raw) || $raw instanceof stdClass) {
            return $raw;
        }

        if (! is_string($raw)) {
            return new stdClass;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new stdClass;
        }

        // reason: ADR-0006 — an empty map must serialise as `{}`, not `[]`.
        if ($decoded === [] || ! is_array($decoded)) {
            return new stdClass;
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveObservedProperty(Request $request, mixed $observedPropertyId): ?array
    {
        if (! is_int($observedPropertyId) && ! (is_string($observedPropertyId) && ctype_digit($observedPropertyId))) {
            return null;
        }

        $observedProperty = ObservedProperty::query()->find((int) $observedPropertyId);
        if (! $observedProperty instanceof ObservedProperty) {
            return null;
        }

        return new ObservedPropertyResource($observedProperty)->toArray($request);
    }
}
