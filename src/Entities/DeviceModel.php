<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use stdClass;

/**
 * RQ3 DeviceModel entity — see references/RQ3-SPEC.md §1.2.
 *
 * A DeviceModel is a reusable template for physical devices: it pins the
 * `config_schema` that future Configuration rows must satisfy, the list of
 * Sensors a device of this model exposes, and the set of connector
 * DeviceModels that can host it.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property stdClass|array<string, mixed>|null $config_schema
 * @property string|null $decoder_ref
 * @property stdClass|array<string, mixed>|null $properties
 */
final class DeviceModel extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'device_models';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'config_schema',
        'decoder_ref',
        'properties',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'config_schema' => JsonObject::class,
            'properties' => JsonObject::class,
        ];
    }

    /**
     * @return BelongsToMany<Sensor, $this>
     */
    public function sensors(): BelongsToMany
    {
        return $this->belongsToMany(
            Sensor::class,
            'device_model_sensors',
            'device_model_id',
            'sensor_id',
        )->withPivot(['id', 'observed_property_id', 'unit_of_measurement', 'name_template']);
    }

    /**
     * @return HasMany<DeviceModelSensor, $this>
     */
    public function deviceModelSensors(): HasMany
    {
        return $this->hasMany(DeviceModelSensor::class, 'device_model_id');
    }

    /**
     * Connector DeviceModels that are declared compatible with this device
     * DeviceModel. Self-M:N via `device_model_connector_compat`.
     *
     * @return BelongsToMany<DeviceModel, $this>
     */
    public function compatibleConnectorModels(): BelongsToMany
    {
        return $this->belongsToMany(
            DeviceModel::class,
            'device_model_connector_compat',
            'device_model_id',
            'connector_device_model_id',
        );
    }

    /**
     * @return HasMany<Configuration, $this>
     */
    public function configurations(): HasMany
    {
        return $this->hasMany(Configuration::class, 'device_model_id');
    }

    /**
     * @return array<string, string>
     */
    public static function odataProperties(): array
    {
        return [
            'id' => 'id',
            'name' => 'name',
            'description' => 'description',
            'decoderRef' => 'decoder_ref',
        ];
    }

    /**
     * @return list<string>
     */
    public static function odataSelectableProperties(): array
    {
        return [
            ...array_keys(self::odataProperties()),
            'configSchema',
            'properties',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Sensors' => 'sensors',
            'CompatibleConnectorModels' => 'compatibleConnectorModels',
            'Configurations' => 'configurations',
        ];
    }
}
