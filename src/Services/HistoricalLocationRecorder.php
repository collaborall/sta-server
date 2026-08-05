<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * Records a HistoricalLocation snapshot when a Thing's Location association
 * changes.
 *
 * Implements the OGC 15-078r6 § 8.2.3 mutation trigger and § 8.2.1.1
 * relationship semantics. The recorder is the **single** entry point for
 * inserting `historical_locations` rows — every code path that mutates a
 * Thing's locations (controller `attach/detach/sync`, model observer if
 * added, direct POST to `/HistoricalLocations`) funnels through `record()`.
 *
 * Idempotency rule (epic + ADR-0009): if a HistoricalLocation for the same
 * `(thing_id, time-truncated-to-the-second)` already exists, reuse it and
 * extend the snapshot with any locations not yet linked. This prevents the
 * common "sync = detach + attach" pattern from emitting two rows for one
 * logical change.
 */
final readonly class HistoricalLocationRecorder
{
    public function __construct(
        private ConnectionInterface $connection,
    ) {}

    public static function default(): self
    {
        return new self(DB::connection('pgsql_sta'));
    }

    /**
     * Record a HistoricalLocation row for a Thing's current location set.
     *
     * @param list<int>|null $locationIds Locations to associate with the
     *                                    snapshot. When null, the recorder reads the Thing's current
     *                                    `locations()` pivot. Pass an explicit list when the mutation is
     *                                    mid-flight and the pivot is not yet in its post-mutation state.
     */
    public function record(Thing $thing, ?array $locationIds = null, ?CarbonInterface $at = null): HistoricalLocation
    {
        $time = ($at ?? CarbonImmutable::now())->toImmutable()->startOfSecond();

        /** @var HistoricalLocation $result */
        $result = $this->connection->transaction(function () use ($thing, $locationIds, $time): HistoricalLocation {
            $snapshot = $this->resolveOrCreate($thing, $time);
            $this->syncLocations($snapshot, $thing, $locationIds);

            return $snapshot;
        });

        return $result;
    }

    private function resolveOrCreate(Thing $thing, CarbonInterface $time): HistoricalLocation
    {
        $existing = HistoricalLocation::query()
            ->where('thing_id', $thing->getKey())
            ->where('time', $time)
            ->first();

        if ($existing instanceof HistoricalLocation) {
            return $existing;
        }

        /** @var int $thingId */
        $thingId = $thing->getKey();

        $snapshot = new HistoricalLocation;
        $snapshot->thing_id = $thingId;
        $snapshot->time = $time;
        $snapshot->save();

        return $snapshot;
    }

    /**
     * @param list<int>|null $explicitLocationIds
     */
    private function syncLocations(HistoricalLocation $snapshot, Thing $thing, ?array $explicitLocationIds): void
    {
        if ($explicitLocationIds === null) {
            $explicitLocationIds = $thing->locations()
                ->pluck('locations.id')
                ->map(static function (mixed $id): int {
                    if (is_int($id)) {
                        return $id;
                    }
                    if (is_string($id) && ctype_digit($id)) {
                        return (int) $id;
                    }

                    return 0;
                })
                ->filter(static fn (int $id): bool => $id > 0)
                ->values()
                ->all();
        }

        if ($explicitLocationIds === []) {
            return;
        }

        // reason: syncWithoutDetaching guarantees idempotency on the pivot —
        // re-recording the same snapshot in the same second does not duplicate
        // rows. We never remove a previously-associated Location from a past
        // snapshot, because the snapshot is a historical record of "what was
        // associated at this moment" and that fact is immutable once recorded.
        $snapshot->locations()->syncWithoutDetaching($explicitLocationIds);
    }
}
