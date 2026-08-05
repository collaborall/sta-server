<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Factories;

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\Observation;

/**
 * Typed factory wrapper for `Observation` (OGC 15-078r6 § 8.2.7).
 *
 * STA-022 chokepoint - see `ThingFactory` docblock for the pattern.
 *
 * `datastream_id` and `feature_of_interest_id` FKs are required by the
 * schema; callers pass them via `$overrides`. `result` is uncast at the
 * Eloquent layer (ADR-0011 decision #1) so the factory hands the value
 * through as-is.
 */
final class ObservationFactory
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): Observation
    {
        $attributes = array_merge([
            'phenomenon_time' => CarbonImmutable::now(),
            'result' => 21.5,
            'result_quality' => [],
            'parameters' => [],
        ], $overrides);

        $observation = new Observation;
        $observation->fill($attributes);
        $observation->save();

        return $observation;
    }
}
