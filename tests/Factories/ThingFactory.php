<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Factories;

use Collaborall\TestbedSensordataServer\Entities\Thing;

/**
 * Typed factory wrapper for `Thing` (OGC 15-078r6 § 8.2.1).
 *
 * STA-022 chokepoint: Eloquent's `Model::query()->create([...])` returns
 * `mixed` to PHPStan because the static analyser cannot narrow the call
 * target. Tests that need `$thing->getKey()` then bleed `mixed` into every
 * downstream assertion. This wrapper isolates the single `mixed`->typed
 * conversion behind a typed `create()` signature; the rest of the test
 * suite can treat the returned `Thing` as a concrete typed value.
 *
 * Pattern parallels STA-021's `StaResponse` chokepoint.
 *
 * @see lessons-learned/sta-server.md - STA-021/022 chokepoint discipline.
 */
final class ThingFactory
{
    /**
     * @param array<string, mixed> $overrides
     */
    public static function create(array $overrides = []): Thing
    {
        $attributes = array_merge([
            'name' => 'Thing-'.uniqid(),
            'description' => 'Factory-built Thing for tests.',
            'properties' => [],
        ], $overrides);

        $thing = new Thing;
        $thing->fill($attributes);
        $thing->save();

        return $thing;
    }
}
