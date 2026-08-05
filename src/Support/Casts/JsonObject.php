<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Support\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use JsonException;
use stdClass;

/**
 * Eloquent cast for OGC SensorThings Map-typed JSON columns.
 *
 * OGC 15-078r6 § 8.2.1 (Thing.properties), § 8.2.4 (Datastream.properties),
 * § 8.2.5 (Sensor.properties), § 8.2.6 (ObservedProperty.properties),
 * § 8.2.7 (Observation.parameters) and § 8.2.8 (FeatureOfInterest.properties)
 * all define the property as a JSON **Map** (object), distinct from a JSON
 * Array. An empty map must serialise as `{}`, never as `[]` — every
 * conformance-test parser asserts the object shape.
 *
 * Laravel's built-in `array` cast decodes JSON `{}` and JSON `[]` into the
 * same PHP value (`[]`), so a subsequent `json_encode` round-trips an empty
 * object back as `[]`. This cast preserves the object shape:
 *
 *  - get(): empty object/empty array → `stdClass`; populated map → assoc
 *    array (json_encodes as an object thanks to its string keys); `null`
 *    → `null`.
 *  - set(): `stdClass` / empty array → literal `{}`; populated map → JSON
 *    object via json_encode; `null` → `null`.
 *
 * Documented in `docs/adr/0006-object-map-serialization.md`. Every entity
 * with a Map column must use this cast — `'properties' => JsonObject::class`.
 *
 * @implements CastsAttributes<stdClass|array<string, mixed>|null, stdClass|array<string, mixed>|null>
 */
final class JsonObject implements CastsAttributes
{
    /**
     * @param Model $model
     * @param array<string, mixed> $attributes
     */
    public function get($model, string $key, mixed $value, array $attributes): stdClass|array|null
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof stdClass) {
            return $value;
        }

        if (is_array($value)) {
            return $this->normaliseMap($value);
        }

        if (! is_string($value)) {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($value, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        return $this->normaliseMap($decoded);
    }

    /**
     * @param array<mixed, mixed> $decoded
     * @return stdClass|array<string, mixed>
     */
    private function normaliseMap(array $decoded): stdClass|array
    {
        // reason: PHP cannot distinguish JSON `{}` from JSON `[]` after
        // assoc decoding — both become `[]`. Treating empty as a stdClass
        // guarantees the next json_encode emits `{}` (OGC Map shape).
        if ($decoded === []) {
            return new stdClass;
        }

        /** @var array<string, mixed> $map */
        $map = [];
        foreach ($decoded as $k => $v) {
            $map[(string) $k] = $v;
        }

        return $map;
    }

    /**
     * @param Model $model
     * @param array<string, mixed> $attributes
     */
    public function set($model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof stdClass) {
            return ((array) $value) === [] ? '{}' : $this->encode((array) $value);
        }

        if (is_array($value)) {
            return $value === [] ? '{}' : $this->encode($value);
        }

        if (is_string($value)) {
            // reason: pass through pre-encoded JSON so seeders / migrations
            // that write raw JSON literals continue to work. Validate by
            // attempting a decode round-trip; if it fails, encode the
            // original string as a JSON string value.
            try {
                json_decode($value, flags: JSON_THROW_ON_ERROR);

                return $value;
            } catch (JsonException) {
                return $this->encode($value);
            }
        }

        return $this->encode($value);
    }

    private function encode(mixed $value): string
    {
        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
