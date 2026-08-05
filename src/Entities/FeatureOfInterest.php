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
use Illuminate\Database\Eloquent\Relations\HasMany;
use Override;
use stdClass;

/**
 * Eloquent representation of an OGC SensorThings `FeatureOfInterest`.
 *
 * Implements OGC 15-078r6 § 8.2.8. A FeatureOfInterest is the geographic
 * feature an Observation is "about" — semantically distinct from the
 * Thing's Location even when geometrically identical. Geometry is stored
 * as PostGIS `geometry(Geometry, 4326)` and emitted as GeoJSON over the
 * wire via the shared PostGisGeometry cast (docs/adr/0007); this is the
 * second adopter of the cast after Location, confirming it generalises
 * across geometry-bearing entities.
 *
 * Bound to the dedicated `pgsql_sta` connection (RULES.md R3.1); fillable
 * columns are listed explicitly (RULES.md R6.3).
 *
 * The OGC navigation property `Observations` (inverse: each Observation
 * has at most one FeatureOfInterest) lands when STA-008 adds the
 * Observation entity — the resource emits the link today; the target
 * endpoint returns 404 until then.
 *
 * @property int $id
 * @property string $name
 * @property string $description
 * @property string $encoding_type
 * @property array<string, mixed>|null $feature
 * @property stdClass|array<string, mixed>|null $properties
 */
final class FeatureOfInterest extends Model implements OdataExpandableEntity, OdataFilterableEntity, OdataSpatiallyFilterableEntity
{
    use HasGeoJsonGeometryColumns;

    protected $table = 'features_of_interest';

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
        return ['feature'];
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'description',
        'encoding_type',
        'feature',
        'properties',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'feature' => PostGisGeometry::class,
            'properties' => JsonObject::class,
        ];
    }

    /**
     * OGC 15-078r6 § 8.2.8 — a FeatureOfInterest has 0..* Observations
     * (STA-008). FK lives on the Observation side, `ON DELETE RESTRICT`.
     *
     * @return HasMany<Observation, $this>
     */
    public function observations(): HasMany
    {
        return $this->hasMany(Observation::class, 'feature_of_interest_id');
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
            'feature',
            'properties',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Observations' => 'observations',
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
            'feature' => 'feature',
        ];
    }
}
