<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataExpandableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataSpatiallyFilterableEntity;
use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Collaborall\TestbedSensordataServer\Support\Casts\PostGisGeometry;
use Collaborall\TestbedSensordataServer\Support\Concerns\HasGeoJsonGeometryColumns;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Override;
use stdClass;

/**
 * Eloquent representation of an OGC SensorThings `Location`.
 *
 * Implements OGC 15-078r6 § 8.2.2. A Location describes the geographic
 * placement of one or more Things; geometry is stored as PostGIS
 * `geometry(Geometry, 4326)` and emitted as GeoJSON over the wire via the
 * shared PostGisGeometry cast (see docs/adr/0007-postgis-geojson-cast.md).
 *
 * Bound to the dedicated `pgsql_sta` connection (RULES.md R3.1); fillable
 * columns are listed explicitly (RULES.md R6.3).
 *
 * The `things()` relation backs the `Things(id)/Locations` nested-path route
 * and the inverse `Locations(id)/Things` lookup. The pivot is many-to-many
 * per OGC § 8.2.1.1 even though v1 only supports a single `encodingType` —
 * the spec admits a Thing carrying multiple Locations across encodings.
 *
 * @property int $id
 * @property string $name
 * @property string|null $description
 * @property string $encoding_type
 * @property array<string, mixed>|null $location
 * @property stdClass|array<string, mixed>|null $properties
 */
final class Location extends Model implements OdataExpandableEntity, OdataFilterableEntity, OdataSpatiallyFilterableEntity
{
    use HasGeoJsonGeometryColumns;

    protected $table = 'locations';

    protected $connection = 'pgsql_sta';

    /**
     * Geometry columns rewritten as ST_AsGeoJSON(...) in every SELECT so
     * the PostGisGeometry cast decodes a JSON string instead of paying an
     * extra DB round-trip per attribute access. See ADR-0014.
     *
     * @return list<string>
     */
    protected static function geoJsonGeometryColumns(): array
    {
        return ['location'];
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'encoding_type',
        'location',
        'properties',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'location' => PostGisGeometry::class,
            'properties' => JsonObject::class,
        ];
    }

    /**
     * @return BelongsToMany<Thing, $this, ThingLocationPivot, 'pivot'>
     */
    public function things(): BelongsToMany
    {
        return $this->belongsToMany(Thing::class, 'thing_locations', 'location_id', 'thing_id')
            ->using(ThingLocationPivot::class);
    }

    /**
     * OGC 15-078r6 § 8.2.3 — a Location can appear in 0..* HistoricalLocation
     * snapshots through the `historical_location_locations` pivot. Rows are
     * inserted by `HistoricalLocationRecorder` (see docs/adr/0009).
     *
     * @return BelongsToMany<HistoricalLocation, $this>
     */
    public function historicalLocations(): BelongsToMany
    {
        return $this->belongsToMany(
            HistoricalLocation::class,
            'historical_location_locations',
            'location_id',
            'historical_location_id',
        );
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
        ];
    }

    /**
     * @return list<string>
     */
    public static function odataSelectableProperties(): array
    {
        return [
            ...array_keys(self::odataProperties()),
            'location',
            'properties',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Things' => 'things',
            'HistoricalLocations' => 'historicalLocations',
        ];
    }

    /**
     * OGC § 9.3.3.5 — the geometry properties a client may pass to a spatial
     * `$filter` geo-function. Value is the hard-coded PostGIS column name.
     *
     * @return array<string, string>
     */
    public static function odataGeometryProperties(): array
    {
        return [
            'location' => 'location',
        ];
    }
}
