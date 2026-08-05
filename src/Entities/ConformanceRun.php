<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Entities;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Override;

/**
 * Eloquent record for one HTTP-triggered OGC conformance run.
 *
 * Implements §3.4 of `docs/management-api-spec.md` (STA-043). Persists the
 * lifecycle of one queue-driven invocation of the ADR-0016 scenario runner
 * so a portal can poll the status and fetch results via HTTP.
 *
 * Lifecycle (per spec §3.3):
 *   queued    — row inserted by the POST handler; job not yet picked up
 *   running   — job worker took the row and is iterating scenarios
 *   completed — terminal: results + report_path are populated
 *   failed    — terminal: the run errored; summary carries the message
 *
 * The model lives on `pgsql_sta` and uses a TEXT-encoded UUID PK assigned
 * via the model `creating` event so callers can rely on `$run->id`
 * immediately after `->save()` without re-reading the row.
 *
 * @property string $id
 * @property string $status
 * @property CarbonImmutable $queued_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property int|null $duration_ms
 * @property string|null $overall
 * @property array<string, mixed>|null $summary
 * @property list<array<string, mixed>>|null $scenarios
 * @property string|null $oracle_url
 * @property array<string, mixed>|null $oracle_diff
 * @property string|null $report_path
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class ConformanceRun extends Model
{
    public const string STATUS_QUEUED = 'queued';

    public const string STATUS_RUNNING = 'running';

    public const string STATUS_COMPLETED = 'completed';

    public const string STATUS_FAILED = 'failed';

    /** @var list<string> Terminal states the retention prune sweeps. */
    public const array TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
    ];

    protected $table = 'conformance_runs';

    protected $connection = 'pgsql_sta';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'status',
        'queued_at',
        'started_at',
        'finished_at',
        'duration_ms',
        'overall',
        'summary',
        'scenarios',
        'oracle_url',
        'oracle_diff',
        'report_path',
    ];

    /**
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'queued_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'duration_ms' => 'integer',
            'summary' => 'array',
            'scenarios' => 'array',
            'oracle_diff' => 'array',
        ];
    }

    /**
     * Assign a UUID to a new row before the INSERT statement is issued.
     * `static::creating` is the Eloquent hook called inside `save()`
     * after the model attributes are stamped with timestamps and before
     * the INSERT — exactly where the PK must be set.
     */
    #[Override]
    protected static function boot(): void
    {
        parent::boot();

        self::creating(static function (self $run): void {
            if (! is_string($run->getAttribute('id')) || $run->getAttribute('id') === '') {
                $run->setAttribute('id', (string) Str::uuid());
            }
        });
    }
}
