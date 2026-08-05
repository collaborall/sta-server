<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Reject GeoJSON payloads whose `crs` member advertises a non-4326 SRID.
 *
 * GeoJSON RFC 7946 § 4 deprecates the `crs` member and pins the default to
 * WGS 84 (EPSG:4326). The OGC SensorThings API inherits that pinning
 * (RULES.md R3.4 + ADR-0007). Payloads without a `crs` member are accepted
 * and assumed to be 4326.
 *
 * The PostGisGeometry cast carries a defence-in-depth re-check for callers
 * that bypass the FormRequest (model factories, console seeders); the rule
 * here is the inbound HTTP guard so the cast's SRID check is not reached.
 */
final class GeoJsonCrsIs4326 implements ValidationRule
{
    /**
     * @param Closure(string, ?string=): PotentiallyTranslatedString $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || ! array_key_exists('crs', $value)) {
            return;
        }

        /** @var mixed $crs */
        $crs = $value['crs'];

        if (! is_array($crs)) {
            $fail("{$attribute}.crs must be an object when present.");

            return;
        }

        $properties = $crs['properties'] ?? null;

        if (! is_array($properties)) {
            return;
        }

        $name = $properties['name'] ?? null;

        if (! is_string($name) || $name === '') {
            return;
        }

        $normalised = strtoupper($name);
        $acceptable = [
            'EPSG:4326',
            'URN:OGC:DEF:CRS:EPSG::4326',
            'URN:OGC:DEF:CRS:OGC:1.3:CRS84',
            'HTTP://WWW.OPENGIS.NET/DEF/CRS/EPSG/0/4326',
        ];

        if (! in_array($normalised, $acceptable, true)) {
            $fail("{$attribute} crs must reference EPSG:4326 (WGS 84); got '{$name}'.");
        }
    }
}
