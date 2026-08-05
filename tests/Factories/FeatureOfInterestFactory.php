<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Factories;

use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;

/**
 * Typed factory wrapper for `FeatureOfInterest` (OGC 15-078r6 § 8.2.8).
 *
 * STA-022 chokepoint - see `ThingFactory` docblock for the pattern.
 */
final class FeatureOfInterestFactory
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): FeatureOfInterest
    {
        $attributes = array_merge([
            'name' => 'FoI-'.uniqid(),
            'description' => 'Factory-built FeatureOfInterest for tests.',
            'encoding_type' => 'application/geo+json',
            'feature' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
            'properties' => [],
        ], $overrides);

        $foi = new FeatureOfInterest;
        $foi->fill($attributes);
        $foi->save();

        return $foi;
    }
}
