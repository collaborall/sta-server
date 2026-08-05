<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities\Observers;

use Carbon\CarbonImmutable;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Entities\ThingLocationPivot;
use Collaborall\TestbedSensordataServer\Services\HistoricalLocationRecorder;

/**
 * Eloquent observer on the `thing_locations` pivot.
 *
 * Implements the OGC 15-078r6 § 8.2.3 mutation trigger: every successful
 * insert or delete on the pivot creates / extends a HistoricalLocation row
 * for the affected Thing, capturing the Thing's *current* set of Locations
 * at that instant. See docs/adr/0009.
 *
 * Idempotency is handled by `HistoricalLocationRecorder::record()` — a
 * `sync([...])` call that issues N inserts + M deletes in the same
 * second collapses into one HistoricalLocation row, not N+M.
 */
final readonly class ThingLocationPivotObserver
{
    public function __construct(
        private HistoricalLocationRecorder $recorder,
    ) {}

    public function created(ThingLocationPivot $pivot): void
    {
        $this->record($pivot);
    }

    public function deleted(ThingLocationPivot $pivot): void
    {
        $this->record($pivot);
    }

    private function record(ThingLocationPivot $pivot): void
    {
        $thingIdRaw = $pivot->getAttribute('thing_id');
        if (is_int($thingIdRaw)) {
            $thingId = $thingIdRaw;
        } elseif (is_string($thingIdRaw) && ctype_digit($thingIdRaw)) {
            $thingId = (int) $thingIdRaw;
        } else {
            return;
        }

        /** @var Thing|null $thing */
        $thing = Thing::query()->find($thingId);
        if ($thing === null) {
            return;
        }

        $this->recorder->record($thing, null, CarbonImmutable::now());
    }
}
