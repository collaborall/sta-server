<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Factories;

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;

/**
 * Typed factory wrapper for `HistoricalLocation` (OGC 15-078r6 § 8.2.3).
 *
 * STA-022 chokepoint - see `ThingFactory` docblock for the pattern.
 * The `thing_id` override is mandatory in practice because the column
 * is `NOT NULL` per the STA-004 migration; callers pass it via the
 * `$overrides` array.
 */
final class HistoricalLocationFactory
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): HistoricalLocation
    {
        $attributes = array_merge([
            'time' => CarbonImmutable::now(),
        ], $overrides);

        $hl = new HistoricalLocation;
        $hl->fill($attributes);
        $hl->save();

        return $hl;
    }
}
