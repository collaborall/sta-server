<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Carbon\CarbonInterface;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Override;

/**
 * Eloquent representation of an OGC SensorThings `HistoricalLocation`.
 *
 * Implements OGC 15-078r6 § 8.2.3. A HistoricalLocation snapshots the
 * Locations associated with a Thing at the instant the association changed.
 * The mutation-time trigger is owned by `HistoricalLocationRecorder` and
 * fires on Thing↔Location attach/detach/sync (see docs/adr/0009).
 *
 * Bound to the dedicated `pgsql_sta` connection (RULES.md R3.1); fillable
 * columns are listed explicitly (RULES.md R6.3).
 *
 * Unlike most STA entities, HistoricalLocation has **no** `properties` field
 * per OGC § 8.2.3 — the entity carries only `time` plus the navigation
 * properties `Thing` and `Locations`.
 *
 * @property int $id
 * @property int $thing_id
 * @property CarbonInterface $time
 */
final class HistoricalLocation extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'historical_locations';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'thing_id',
        'time',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'time' => 'datetime',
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
     * @return BelongsToMany<Location, $this>
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(
            Location::class,
            'historical_location_locations',
            'historical_location_id',
            'location_id',
        );
    }

    /**
     * @return array<string, string>
     */
    public static function odataProperties(): array
    {
        return [
            'id' => 'id',
            'time' => 'time',
        ];
    }

    /**
     * @return list<string>
     */
    public static function odataSelectableProperties(): array
    {
        return array_keys(self::odataProperties());
    }

    /**
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Thing' => 'thing',
            'Locations' => 'locations',
        ];
    }
}
