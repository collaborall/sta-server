<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Factories;

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;

/**
 * Typed factory wrapper for `Datastream` (OGC 15-078r6 § 8.2.4).
 *
 * STA-022 chokepoint - see `ThingFactory` docblock for the pattern.
 *
 * The three FKs (`thing_id`, `sensor_id`, `observed_property_id`) are
 * required by the schema (R3) and must be supplied via `$overrides`.
 * Callers typically pass `ThingFactory::create()->id` etc.
 */
final class DatastreamFactory
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): Datastream
    {
        $attributes = array_merge([
            'name' => 'Datastream-'.uniqid(),
            'description' => 'Factory-built Datastream for tests.',
            'unit_of_measurement' => [
                'name' => 'Celsius',
                'symbol' => 'C',
                'definition' => 'https://qudt.org/vocab/unit/DEG_C',
            ],
            'observation_type' => ObservationTypes::MEASUREMENT,
            'properties' => [],
        ], $overrides);

        $datastream = new Datastream;
        $datastream->fill($attributes);
        $datastream->save();

        return $datastream;
    }
}
