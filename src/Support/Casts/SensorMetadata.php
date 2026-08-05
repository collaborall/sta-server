<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Support\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/**
 * Eloquent cast for the OGC SensorThings `Sensor.metadata` property.
 *
 * OGC 15-078r6 § 8.2.5 types `metadata` as a single value whose interpretation
 * is defined by `encodingType` — a URL for `application/pdf` / SensorML, inline
 * markup for `text/xml`, an inline document for `application/json`, and so on.
 * The column is stored as TEXT (see the create-sensors migration).
 *
 * Clients legitimately send `metadata` either as a JSON **string** (a URL or an
 * already-serialised blob) or, when `encodingType` is `application/json`, as an
 * inline JSON **object**. The reference server (FROST) accepts both; rejecting
 * the object with STA-422 was an interop gap reported in Geonovum testbed
 * discussion #10.
 *
 * This cast normalises on write so both shapes persist as canonical text:
 *  - a string is stored verbatim (existing behaviour — URLs, inline XML, and
 *    caller-serialised JSON strings round-trip unchanged);
 *  - an object / array is serialised to its canonical JSON text using the same
 *    encoding flags as {@see SensorController}
 *    so the wire form is stable.
 *
 * Reads return the stored text as-is; the value is always a string on the wire,
 * consistent with the TEXT column and the response schema in
 * {@see SensorResource}.
 *
 * @implements CastsAttributes<string|null, string|array<mixed>|stdClass|null>
 */
final class SensorMetadata implements CastsAttributes
{
    /**
     * @param Model $model
     * @param array<string, mixed> $attributes
     */
    public function get($model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        // reason: the column is TEXT, so a read is always string|null; the
        // scalar branch keeps the cast total for PHPStan (level max) without
        // casting `mixed`.
        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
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

        if (is_string($value)) {
            return $value;
        }

        if ($value instanceof stdClass || is_array($value)) {
            return json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        }

        // reason: scalars never reach here — validation constrains `metadata`
        // to a string or a JSON object/array — but coerce defensively so the
        // TEXT column never receives a non-string.
        if (is_scalar($value)) {
            return (string) $value;
        }

        return json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
