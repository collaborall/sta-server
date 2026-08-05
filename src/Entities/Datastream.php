<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Collaborall\TestbedSensordataServer\Support\Casts\PostGisGeometry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use stdClass;

/**
 * Eloquent representation of an OGC SensorThings `Datastream`.
 *
 * Implements OGC 15-078r6 § 8.2.4. A Datastream is the pivot entity that
 * connects a Thing, a Sensor and an ObservedProperty under a single unit of
 * measurement; every Observation (STA-008) belongs to exactly one
 * Datastream. The three FKs are `ON DELETE RESTRICT` because losing a
 * Datastream's parent would leave its Observations dangling — see
 * `2026_05_19_000600_create_datastreams_table.php`.
 *
 * Bound to the dedicated `pgsql_sta` connection (RULES.md R3.1); fillable
 * columns are listed explicitly (RULES.md R6.3).
 *
 * The derived `phenomenonTime` and `resultTime` per OGC § 8.2.4 are **not**
 * stored — they're computed at resource-emission time from the related
 * Observations rows (ADR-0010, Option A). The model carries no attributes
 * for them.
 *
 * `unitOfMeasurement` is a JSON Map of three keys (`name`, `symbol`,
 * `definition`); per OGC 18-088 Table 10 their values MAY be null and SHALL
 * be null for a unitless Datastream (e.g. `OM_TruthObservation`). The request
 * layer normalises missing keys to null before persistence. `properties`
 * is the OGC free-form Map. Both use the JsonObject cast so the empty value
 * round-trips as `{}` (ADR-0006). `observedArea` is an optional client-supplied GeoJSON polygon
 * stored as PostGIS `geometry(Geometry, 4326)` via the shared
 * PostGisGeometry cast (ADR-0007).
 *
 * @property int $id
 * @property string $name
 * @property string $description
 * @property stdClass|array<string, mixed>|null $unit_of_measurement
 * @property string $observation_type
 * @property array<string, mixed>|null $observed_area
 * @property stdClass|array<string, mixed>|null $properties
 * @property int $thing_id
 * @property int $sensor_id
 * @property int $observed_property_id
 */
final class Datastream extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'datastreams';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'unit_of_measurement',
        'observation_type',
        'observed_area',
        'properties',
        'thing_id',
        'sensor_id',
        'observed_property_id',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'unit_of_measurement' => JsonObject::class,
            'properties' => JsonObject::class,
            'observed_area' => PostGisGeometry::class,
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

    /**
     * OGC 15-078r6 § 8.2.4 — a Datastream has 0..* Observations (STA-008).
     * FK lives on the Observation side and is `ON DELETE RESTRICT` — losing
     * a Datastream while its Observations still exist would orphan them.
     *
     * @return HasMany<Observation, $this>
     */
    public function observations(): HasMany
    {
        return $this->hasMany(Observation::class, 'datastream_id');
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
            'observationType' => 'observation_type',
        ];
    }

    /**
     * @return list<string>
     */
    public static function odataSelectableProperties(): array
    {
        return [
            ...array_keys(self::odataProperties()),
            'unitOfMeasurement',
            'observedArea',
            'phenomenonTime',
            'resultTime',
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
            'Sensor' => 'sensor',
            'ObservedProperty' => 'observedProperty',
            'Observations' => 'observations',
        ];
    }
}
