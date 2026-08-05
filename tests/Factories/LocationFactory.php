<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Factories;

use Collaborall\TestbedSensordataServer\Entities\Location;

/**
 * Typed factory wrapper for `Location` (OGC 15-078r6 § 8.2.2).
 *
 * STA-022 chokepoint - see `ThingFactory` docblock for the pattern.
 * Default geometry is a GeoJSON Point at EPSG:4326 to satisfy the
 * PostGIS column + the `GeoJsonCrsIs4326` validator on write paths
 * (R3.4).
 */
final class LocationFactory
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): Location
    {
        $attributes = array_merge([
            'name' => 'Location-'.uniqid(),
            'description' => 'Factory-built Location for tests.',
            'encoding_type' => 'application/geo+json',
            'location' => ['type' => 'Point', 'coordinates' => [4.0, 52.0]],
            'properties' => [],
        ], $overrides);

        $location = new Location;
        $location->fill($attributes);
        $location->save();

        return $location;
    }
}
