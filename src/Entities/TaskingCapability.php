<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use stdClass;

/**
 * RQ3 TaskingCapability entity — see references/RQ3-SPEC.md §1.7.
 *
 * Minimal subset of OGC Tasking-Extension (17-079r1). A TaskingCapability
 * belongs to a connector Thing (`type='connector'`) and exposes the set of
 * actions a client may dispatch via Task POSTs.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property int $thing_id
 * @property stdClass|array<string, mixed>|null $tasking_parameters
 * @property stdClass|array<string, mixed>|null $properties
 */
final class TaskingCapability extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'tasking_capabilities';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'thing_id',
        'tasking_parameters',
        'properties',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'tasking_parameters' => JsonObject::class,
            'properties' => JsonObject::class,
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
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'tasking_capability_id');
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
            'thingId' => 'thing_id',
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
            'properties',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Thing' => 'thing',
            'Tasks' => 'tasks',
        ];
    }
}
