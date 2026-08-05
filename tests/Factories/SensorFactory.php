<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Factories;

use Collaborall\TestbedSensordataServer\Entities\Sensor;

/**
 * Typed factory wrapper for `Sensor` (OGC 15-078r6 § 8.2.5).
 *
 * STA-022 chokepoint - see `ThingFactory` docblock for the pattern.
 */
final class SensorFactory
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): Sensor
    {
        $attributes = array_merge([
            'name' => 'Sensor-'.uniqid(),
            'description' => 'Factory-built Sensor for tests.',
            'encoding_type' => 'application/pdf',
            'metadata' => 'https://example.org/sensor.pdf',
            'properties' => [],
        ], $overrides);

        $sensor = new Sensor;
        $sensor->fill($attributes);
        $sensor->save();

        return $sensor;
    }
}
