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
 * RQ3 Task entity — see references/RQ3-SPEC.md §1.7.
 *
 * Minimal subset of OGC Tasking-Extension Task. The MQTT publisher (SPEC §2)
 * fires on every transition into `status='pending'` — i.e. on POST creating
 * a row with `status=pending` and on PATCH updating an existing row from
 * any other status into `pending`.
 *
 * @property int $id
 * @property int $tasking_capability_id
 * @property CarbonInterface $creation_time
 * @property stdClass|array<string, mixed> $tasking_parameters
 * @property string $status
 * @property stdClass|array<string, mixed>|null $result
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $completed_at
 */
final class Task extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'tasks';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'tasking_capability_id',
        'creation_time',
        'tasking_parameters',
        'status',
        'result',
        'started_at',
        'completed_at',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'creation_time' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'tasking_parameters' => JsonObject::class,
            'result' => JsonObject::class,
        ];
    }

    /**
     * @return BelongsTo<TaskingCapability, $this>
     */
    public function taskingCapability(): BelongsTo
    {
        return $this->belongsTo(TaskingCapability::class, 'tasking_capability_id');
    }

    /**
     * @return array<string, string>
     */
    public static function odataProperties(): array
    {
        return [
            'id' => 'id',
            'status' => 'status',
            'creationTime' => 'creation_time',
            'startedAt' => 'started_at',
            'completedAt' => 'completed_at',
            'taskingCapabilityId' => 'tasking_capability_id',
        ];
    }

    /**
     * @return list<string>
     */
    public static function odataSelectableProperties(): array
    {
        return [
            ...array_keys(self::odataProperties()),
            'taskingParameters',
            'result',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'TaskingCapability' => 'taskingCapability',
        ];
    }
}
