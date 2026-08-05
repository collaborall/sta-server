<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;
use stdClass;

/**
 * RQ3 DeviceModel↔Sensor pivot — see references/RQ3-SPEC.md §1.3.
 *
 * Modeled as a first-class Eloquent model (rather than as a plain pivot)
 * because the row carries extra columns the onboarding flow needs:
 * `observed_property_id`, `unit_of_measurement` and `name_template`. The
 * onboarding TaskHandler materialises one Datastream per row of this table.
 *
 * @property int $id
 * @property int $device_model_id
 * @property int $sensor_id
 * @property int $observed_property_id
 * @property stdClass|array<string, mixed>|null $unit_of_measurement
 * @property string|null $name_template
 */
final class DeviceModelSensor extends Model
{
    protected $table = 'device_model_sensors';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_model_id',
        'sensor_id',
        'observed_property_id',
        'unit_of_measurement',
        'name_template',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'unit_of_measurement' => JsonObject::class,
        ];
    }

    /**
     * @return BelongsTo<DeviceModel, $this>
     */
    public function deviceModel(): BelongsTo
    {
        return $this->belongsTo(DeviceModel::class, 'device_model_id');
    }

    /**
     * @return BelongsTo<Sensor, $this>
     */
    public function sensor(): BelongsTo
    {
        return $this->belongsTo(Sensor::class, 'sensor_id');
    }

    /**
     * @return BelongsTo<ObservedProperty, $this>
     */
    public function observedProperty(): BelongsTo
    {
        return $this->belongsTo(ObservedProperty::class, 'observed_property_id');
    }
}
