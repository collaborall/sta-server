<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use stdClass;

/**
 * Eloquent representation of an OGC SensorThings `Thing`.
 *
 * Implements OGC 15-078r6 § 8.2.1. A Thing groups Datastreams, Locations and
 * HistoricalLocations under a single logical asset; this model only models
 * the entity's own columns — navigation properties land in STA-003 / 004.
 *
 * The model is bound to the dedicated `pgsql_sta` connection (RULES.md R3.1)
 * and lists its OGC-defined columns explicitly in `$fillable` (RULES.md R6.3).
 *
 * `properties` is OGC's free-form Map; the JsonObject cast preserves the
 * object shape across the DB round-trip so an empty value serialises as
 * `{}`, not `[]` (see docs/adr/0006-object-map-serialization.md).
 *
 * RQ3 (references/RQ3-SPEC.md §1.1) extended this entity with the
 * `type` taxonomy (`device` / `connector` / `other`) and the optional
 * `controlling_connector_id` self-FK. The taxonomy is validated at the
 * application layer; the FK is enforced at the DB layer with
 * `ON DELETE RESTRICT` so a connector cannot be removed while it still
 * controls devices.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property stdClass|array<string, mixed>|null $properties
 * @property string $type
 * @property int|null $controlling_connector_id
 */
final class Thing extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'things';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'properties',
        'type',
        'controlling_connector_id',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'properties' => JsonObject::class,
        ];
    }

    /**
     * @return BelongsToMany<Location, $this, ThingLocationPivot, 'pivot'>
     */
    public function locations(): BelongsToMany
    {
        return $this->belongsToMany(Location::class, 'thing_locations', 'thing_id', 'location_id')
            ->using(ThingLocationPivot::class);
    }

    /**
     * OGC 15-078r6 § 8.2.3 — a Thing has 0..* HistoricalLocations. The rows
     * are recorded by `HistoricalLocationRecorder` on Thing↔Location mutation
     * (see docs/adr/0009).
     *
     * @return HasMany<HistoricalLocation, $this>
     */
    public function historicalLocations(): HasMany
    {
        return $this->hasMany(HistoricalLocation::class, 'thing_id');
    }

    /**
     * OGC 15-078r6 § 8.2.4 — a Thing has 0..* Datastreams. The FK lives on
     * the Datastreams side and is `ON DELETE RESTRICT` (orphaning a
     * Datastream is bad per OGC).
     *
     * @return HasMany<Datastream, $this>
     */
    public function datastreams(): HasMany
    {
        return $this->hasMany(Datastream::class, 'thing_id');
    }

    /**
     * RQ3 §1.1 — the connector Thing that currently owns this device.
     * Null for `type='connector'` and `type='other'`, and may be null for
     * `type='device'` (device created but not yet onboarded).
     *
     * @return BelongsTo<Thing, $this>
     */
    public function controllingConnector(): BelongsTo
    {
        return $this->belongsTo(Thing::class, 'controlling_connector_id');
    }

    /**
     * RQ3 §1.1 — inverse of {@see controllingConnector}. Only ever populated
     * when this Thing is `type='connector'`.
     *
     * @return HasMany<Thing, $this>
     */
    public function controlledDevices(): HasMany
    {
        return $this->hasMany(Thing::class, 'controlling_connector_id');
    }

    /**
     * RQ3 §1.5 — Configurations attached to this Thing (history + active).
     *
     * @return HasMany<Configuration, $this>
     */
    public function configurations(): HasMany
    {
        return $this->hasMany(Configuration::class, 'thing_id');
    }

    /**
     * RQ3 §1.6 — DeviceSecrets attached to this Thing.
     *
     * @return HasMany<DeviceSecret, $this>
     */
    public function deviceSecrets(): HasMany
    {
        return $this->hasMany(DeviceSecret::class, 'thing_id');
    }

    /**
     * RQ3 §1.7 — TaskingCapabilities exposed by this Thing. Only meaningful
     * for `type='connector'`.
     *
     * @return HasMany<TaskingCapability, $this>
     */
    public function taskingCapabilities(): HasMany
    {
        return $this->hasMany(TaskingCapability::class, 'thing_id');
    }

    /**
     * OGC `$filter` exposure map per ADR-0013. Keys are the OData property
     * names a client may filter on; values are the hard-coded DB column
     * names — these never carry user input and form the load-bearing
     * SQL-injection-safety invariant of the parser.
     *
     * @return array<string, string>
     */
    public static function odataProperties(): array
    {
        return [
            'id' => 'id',
            'name' => 'name',
            'description' => 'description',
            'type' => 'type',
            'controllingConnectorId' => 'controlling_connector_id',
        ];
    }

    /**
     * @return list<string>
     */
    public static function odataSelectableProperties(): array
    {
        return [
            ...array_keys(self::odataProperties()),
            'properties',
        ];
    }

    /**
     * OGC `$expand` navigation property map per ADR-0013 (STA-010b
     * subsequent revisions). Keys are the OGC § 8.2.1 navigation property
     * names (PascalCase, exactly as the spec spells them); values are the
     * Eloquent relation methods declared above.
     *
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Datastreams' => 'datastreams',
            'Locations' => 'locations',
            'HistoricalLocations' => 'historicalLocations',
            'Configurations' => 'configurations',
            'DeviceSecrets' => 'deviceSecrets',
            'ControllingConnector' => 'controllingConnector',
            'ControlledDevices' => 'controlledDevices',
            'TaskingCapabilities' => 'taskingCapabilities',
        ];
    }
}
