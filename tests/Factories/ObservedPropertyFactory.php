<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Factories;

use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;

/**
 * Typed factory wrapper for `ObservedProperty` (OGC 15-078r6 § 8.2.6).
 *
 * STA-022 chokepoint - see `ThingFactory` docblock for the pattern.
 */
final class ObservedPropertyFactory
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): ObservedProperty
    {
        $attributes = array_merge([
            'name' => 'OP-'.uniqid(),
            'definition' => 'https://example.org/observed-property',
            'description' => 'Factory-built ObservedProperty for tests.',
            'properties' => [],
        ], $overrides);

        $op = new ObservedProperty;
        $op->fill($attributes);
        $op->save();

        return $op;
    }
}
