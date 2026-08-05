<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Carbon\CarbonInterface;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;
use stdClass;

/**
 * RQ3 Configuration entity — see references/RQ3-SPEC.md §1.5.
 *
 * One row encodes one snapshot of a Thing's configuration against the
 * declared DeviceModel.config_schema. App-level invariants (max one
 * `active` per `thing_id`; templates carry `thing_id = NULL`) are enforced
 * in the controller and the OnboardingWizard flow — not in the DB.
 *
 * @property int $id
 * @property int|null $thing_id
 * @property int $device_model_id
 * @property string $status
 * @property CarbonInterface $valid_from
 * @property stdClass|array<string, mixed>|null $payload
 * @property stdClass|array<string, mixed>|null $schema_snapshot
 */
final class Configuration extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'configurations';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'thing_id',
        'device_model_id',
        'status',
        'valid_from',
        'payload',
        'schema_snapshot',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'valid_from' => 'datetime',
            'payload' => JsonObject::class,
            'schema_snapshot' => JsonObject::class,
        ];
    }

    /**
     * @return BelongsTo<Thing, $this>
     */
    public function thing(): BelongsTo
    {
        return $this->belongsTo(Thing::class, 'thing_id');
    }

    /**
     * @return BelongsTo<DeviceModel, $this>
     */
    public function deviceModel(): BelongsTo
    {
        return $this->belongsTo(DeviceModel::class, 'device_model_id');
    }

    /**
     * @return array<string, string>
     */
    public static function odataProperties(): array
    {
        return [
            'id' => 'id',
            'status' => 'status',
            'validFrom' => 'valid_from',
            'thingId' => 'thing_id',
            'deviceModelId' => 'device_model_id',
        ];
    }

    /**
     * @return list<string>
     */
    public static function odataSelectableProperties(): array
    {
        return [
            ...array_keys(self::odataProperties()),
            'payload',
            'schemaSnapshot',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Thing' => 'thing',
            'DeviceModel' => 'deviceModel',
        ];
    }
}
