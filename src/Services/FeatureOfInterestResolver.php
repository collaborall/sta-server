<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services;

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Exceptions\ConflictException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;

/**
 * Resolves the FeatureOfInterest for a POST/PUT Observation per
 * OGC 15-078r6 § 10.2.1.
 *
 * Decision tree (also documented in ADR-0012):
 *
 *   1. Client supplied `FeatureOfInterest@iot.id` → confirm existence and
 *      return that id (the FormRequest already validated existence; we
 *      re-confirm because the resolver is also called from non-HTTP paths
 *      like the future bulk-POST endpoint).
 *
 *   2. Client omitted `FeatureOfInterest@iot.id` → auto-derive a FoI from
 *      the Datastream's Thing's most-recently-attached Location, snapshotting
 *      that Location's geometry into a fresh FeatureOfInterest row.
 *
 *   3. Datastream's Thing has no Locations → STA-409 with
 *      `target: FeatureOfInterest` (per `ConflictException::forFoiAutoResolveMissingLocation`).
 *
 * Per OGC § 10.2.1 the FoI snapshot is fixed at insert time and does NOT
 * track subsequent Thing.Locations mutations — once an Observation lands,
 * its `feature_of_interest_id` is immutable except via an explicit PATCH.
 *
 * V1 limitation: every auto-resolve creates a new FeatureOfInterest row
 * even when the Thing's Location has not changed. The OGC spec does not
 * define a deduplication key, and adding a heuristic here would create
 * client-visible behaviour that is hard to walk back. ADR-0012 carries
 * the rationale and a future-work pointer for snapshot deduplication.
 */
final readonly class FeatureOfInterestResolver
{
    /**
     * Resolve the FoI id to associate with a new Observation.
     *
     * @param int $datastreamId the parent Datastream's id (must exist)
     * @param int|null $providedFoiId the explicit FoI reference if any
     * @return int the resolved (or freshly created) FoI id
     *
     * @throws ConflictException when auto-resolution is needed but the
     *                           Datastream's Thing has no Locations
     * @throws NotFoundException when the Datastream itself cannot be loaded
     *                           (should be unreachable in HTTP paths because the FormRequest
     *                           pre-checks existence — but the service contract is robust)
     */
    public function resolve(int $datastreamId, ?int $providedFoiId): int
    {
        if ($providedFoiId !== null) {
            /** @var FeatureOfInterest|null $foi */
            $foi = FeatureOfInterest::query()->find($providedFoiId);
            if ($foi === null) {
                throw NotFoundException::forEntity('FeaturesOfInterest', $providedFoiId);
            }

            return (int) $foi->id;
        }

        /** @var Datastream|null $datastream */
        $datastream = Datastream::query()->with('thing.locations')->find($datastreamId);
        if ($datastream === null) {
            throw NotFoundException::forEntity('Datastreams', $datastreamId);
        }

        $thing = $datastream->thing;
        if ($thing === null) {
            throw ConflictException::forFoiAutoResolveMissingLocation($datastreamId);
        }

        // reason: "current Location" per OGC § 10.2.1 is the most recently
        // attached Location on the Thing. The `thing_locations` pivot
        // carries no timestamp column (STA-003 migration; composite PK
        // only) so we approximate "most recent" via the HistoricalLocation
        // log: the latest HL row for this Thing references its
        // current Location set (STA-004's trigger keeps the HL log in
        // step with every pivot mutation). If no HL rows exist yet, fall
        // back to the highest `locations.id` attached to the Thing — a
        // reasonable proxy when ingestion is single-Location.
        /** @var Location|null $location */
        $location = $thing
            ->historicalLocations()
            ->latest('time')
            ->with('locations')
            ->first()
            ?->locations
            ?->first();

        if ($location === null) {
            /** @var Location|null $location */
            $location = $thing
                ->locations()
                ->orderByDesc('locations.id')
                ->first();
        }

        if ($location === null) {
            throw ConflictException::forFoiAutoResolveMissingLocation($datastreamId);
        }

        // reason: snapshot the Location into a fresh FoI row. The encoding
        // and geometry are copied as-is; the description follows the OGC
        // convention "auto-derived from Location(N)" so consumers can trace
        // the provenance. Per ADR-0012 we do NOT deduplicate snapshots in
        // v1 — every auto-resolve is a new FoI row.
        $locationId = (int) $location->id;
        /** @var FeatureOfInterest $foi */
        $foi = FeatureOfInterest::query()->create([
            'name' => $location->name,
            'description' => 'Auto-derived from Location('.$locationId.').',
            'encoding_type' => $location->encoding_type,
            'feature' => $location->location,
            'properties' => [],
        ]);

        return (int) $foi->id;
    }
}
