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
 * Eloquent representation of an OGC SensorThings `Observation`.
 *
 * Implements OGC 15-078r6 § 8.2.7. An Observation is a single measurement
 * recorded against a Datastream at a given `phenomenon_time`. It is the
 * highest-volume entity in the API; storage is a TimescaleDB hypertable
 * partitioned on `phenomenon_time` (see ADR-0011 + the
 * `2026_05_19_000800_create_observations_table.php` migration).
 *
 * Composite primary key `(id, phenomenon_time)` is mandated by TimescaleDB.
 * `id` remains unique on its own thanks to the dedicated sequence attached
 * after `create_hypertable`, so `Model::find($id)` and the implicit
 * UPDATE/DELETE-by-PK code paths behave like a normal single-PK Eloquent
 * model. The composite shape is invisible to single-row operations because
 * `id` is the de-facto unique key.
 *
 * Casts:
 *   - `phenomenon_time` / `result_time` → datetime (Carbon)
 *   - `result_quality` / `parameters`    → JsonObject (Map per ADR-0006)
 *
 * `result` is **not** cast. Per OGC § 8.2.7 the value is free-form per OMS —
 * number, string, vector, complex Map, etc. We store and emit the raw JSON
 * untouched (ADR-0011 decision #4); applying JsonObject would coerce scalar
 * results into Maps and break the spec contract.
 *
 * Bound to the dedicated `pgsql_sta` connection (RULES.md R3.1); fillable
 * columns are listed explicitly (RULES.md R6.3).
 *
 * @property int $id
 * @property int $datastream_id
 * @property int $feature_of_interest_id
 * @property CarbonInterface $phenomenon_time
 * @property CarbonInterface|null $result_time
 * @property mixed $result
 * @property stdClass|array<string, mixed>|null $result_quality
 * @property stdClass|array<string, mixed>|null $parameters
 */
final class Observation extends Model implements OdataExpandableEntity, OdataFilterableEntity
{
    protected $table = 'observations';

    protected $connection = 'pgsql_sta';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'datastream_id',
        'feature_of_interest_id',
        'phenomenon_time',
        'result_time',
        'result',
        'result_quality',
        'parameters',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'phenomenon_time' => 'datetime',
            'result_time' => 'datetime',
            'result_quality' => JsonObject::class,
            'parameters' => JsonObject::class,
        ];
    }

    /**
     * @return BelongsTo<Datastream, $this>
     */
    public function datastream(): BelongsTo
    {
        return $this->belongsTo(Datastream::class, 'datastream_id');
    }

    /**
     * @return BelongsTo<FeatureOfInterest, $this>
     */
    public function featureOfInterest(): BelongsTo
    {
        return $this->belongsTo(FeatureOfInterest::class, 'feature_of_interest_id');
    }

    /**
     * @return array<string, string>
     */
    public static function odataProperties(): array
    {
        return [
            'id' => 'id',
            'phenomenonTime' => 'phenomenon_time',
            'resultTime' => 'result_time',
        ];
    }

    /**
     * @return list<string>
     */
    public static function odataSelectableProperties(): array
    {
        return [
            ...array_keys(self::odataProperties()),
            'result',
            'resultQuality',
            'validTime',
            'parameters',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function odataExpandableRelations(): array
    {
        return [
            'Datastream' => 'datastream',
            'FeatureOfInterest' => 'featureOfInterest',
        ];
    }
}
