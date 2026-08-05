<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use stdClass;

/**
 * Eloquent representation of an OGC SensorThings `ObservedProperty`.
 *
 * Implements OGC 15-078r6 § 8.2.6. An ObservedProperty identifies the
 * phenomenon a Datastream measures (e.g. air temperature). The entity itself
 * is standalone — Datastream (STA-005) carries the FK in the other direction.
 *
 * Bound to the dedicated `pgsql_sta` connection (RULES.md R3.1); fillable
 * columns are listed explicitly (RULES.md R6.3).
 *
 * `properties` is OGC's free-form Map; the JsonObject cast preserves the
 * object shape across the DB round-trip so an empty value serialises as
 * `{}`, not `[]` (see docs/adr/0006-object-map-serialization.md).
 *
 * @property int $id
 * @property string $name
 * @property string $definition
 * @property string $description
 * @property stdClass|array<string, mixed>|null $properties
 */
final class ObservedProperty extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'observed_properties';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'definition',
        'description',
        'properties',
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
     * OGC 15-078r6 § 8.2.4 — an ObservedProperty has 0..* Datastreams. The FK
     * lives on the Datastreams side and is `ON DELETE RESTRICT` (orphaning a
     * Datastream is bad per OGC).
     *
     * @return HasMany<Datastream, $this>
     */
    public function datastreams(): HasMany
    {
        return $this->hasMany(Datastream::class, 'observed_property_id');
    }

    /**
     * @return array<string, string>
     */
    public static function odataProperties(): array
    {
        return [
            'id' => 'id',
            'name' => 'name',
            'definition' => 'definition',
            'description' => 'description',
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
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Datastreams' => 'datastreams',
        ];
    }
}
