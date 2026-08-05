<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Custom Eloquent Pivot for the `thing_locations` table.
 *
 * Exists solely so that Eloquent fires `created` and `deleted` model events
 * on every pivot-row insert / delete. The package's
 * `ThingLocationPivotObserver` listens for those events and asks
 * `HistoricalLocationRecorder` to snapshot the Thing's new Location set
 * (OGC 15-078r6 § 8.2.3, ADR-0009).
 *
 * Without this class Eloquent would use the default
 * `Illuminate\Database\Eloquent\Relations\Pivot`, which does not boot model
 * events — so an observer attached to that base class would never fire on
 * `attach/detach/sync` calls. See docs/adr/0009.
 */
final class ThingLocationPivot extends Pivot
{
    protected $table = 'thing_locations';

    protected $connection = 'pgsql_sta';

    public $incrementing = false;

    public $timestamps = false;
}
