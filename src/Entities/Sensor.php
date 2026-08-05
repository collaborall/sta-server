<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Collaborall\TestbedSensordataServer\Support\Casts\SensorMetadata;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use stdClass;

/**
 * Eloquent representation of an OGC SensorThings `Sensor`.
 *
 * Implements OGC 15-078r6 § 8.2.5. A Sensor describes the instrument that
 * produces Observations on a Datastream; the entity itself is standalone —
 * Datastream (STA-005) carries the FK in the other direction.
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
 * @property string $description
 * @property string $encoding_type
 * @property string $metadata
 * @property stdClass|array<string, mixed>|null $properties
 */
final class Sensor extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'sensors';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'encoding_type',
        'metadata',
        'properties',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            // reason: `metadata` accepts a string or an inline JSON object
            // (OGC § 8.2.5 — type follows encodingType); the cast serialises
            // objects to canonical text so the TEXT column stays consistent.
            'metadata' => SensorMetadata::class,
            'properties' => JsonObject::class,
        ];
    }

    /**
     * OGC 15-078r6 § 8.2.4 — a Sensor has 0..* Datastreams. The FK lives on
     * the Datastreams side and is `ON DELETE RESTRICT` (orphaning a
     * Datastream is bad per OGC).
     *
     * @return HasMany<Datastream, $this>
     */
    public function datastreams(): HasMany
    {
        return $this->hasMany(Datastream::class, 'sensor_id');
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
            'encodingType' => 'encoding_type',
            'metadata' => 'metadata',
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
