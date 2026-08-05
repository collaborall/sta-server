<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use Throwable;

/**
 * HTTP 409 — request collided with the current state of the resource.
 *
 * The dominant cause in this package is FK ON DELETE RESTRICT: deleting a
 * Thing / Sensor / ObservedProperty that has dependent Datastreams violates
 * the constraint and surfaces here. Maps to the OGC error envelope with code
 * STA-409. The `target` field carries the resource path of the entity that
 * could not be deleted so the caller can correlate the failure.
 */
final class ConflictException extends StaException
{
    public static function forForeignKey(string $entitySet, int $id, string $message, ?Throwable $previous = null): self
    {
        return new self(
            message: $message,
            errorCode: 'STA-409',
            httpStatus: 409,
            target: "{$entitySet}({$id})",
            previous: $previous,
        );
    }

    /**
     * OGC 15-078r6 § 10.2.1 — when a POST /Observations omits the
     * `FeatureOfInterest@iot.id` reference, the server auto-derives it
     * from the Datastream's Thing's current Location. If that Thing has
     * no Locations the derivation is impossible and the server returns
     * STA-409 with `target: FeatureOfInterest` (per ADR-0012).
     */
    public static function forFoiAutoResolveMissingLocation(int $datastreamId): self
    {
        return new self(
            message: 'Cannot auto-resolve FeatureOfInterest for Datastream('.$datastreamId.'): its Thing has no Location.',
            errorCode: 'STA-409',
            httpStatus: 409,
            target: 'FeatureOfInterest',
        );
    }
}
