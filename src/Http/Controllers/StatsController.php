<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\JsonResponse;

/**
 * Quick-stats endpoint for management portals.
 *
 * Implements §2 of `docs/management-api-spec.md`. Exposes a single
 * `GET /v1.1/stats` endpoint that returns per-entity row counts plus
 * a small Observations sub-block (time bounds + one-week per-day
 * histogram) so a portal can render a dashboard view without
 * paginating through the entity collections.
 *
 * Sits **inside** the `sta.read` gate — counts can be sensitive
 * information about server load. The `StaGate` middleware shipped in
 * `docs/integration/ant-backend/` does not list `sensorthings.stats`
 * in its `BYPASS_ROUTES` constant, so callers without `sta.read`
 * get a 403 via the OGC error envelope. See ADR-0020 for the
 * approximation threshold and the by_day_last_7 direction choice.
 *
 * All eight counts come from `SELECT count(*)`; for `observations`
 * (a TimescaleDB hypertable, potentially huge) the count(*) is first
 * compared against `OBSERVATIONS_APPROXIMATION_THRESHOLD`. When the
 * threshold is exceeded we re-issue the count via the
 * `pg_class.reltuples::bigint` planner estimate and flag the response
 * with `observations_approximate: true`. The planner estimate trails
 * autovacuum by up to one cycle (minutes) — acceptable for portal
 * dashboards and documented in ADR-0020.
 *
 * Observations time bounds use `MIN/MAX(phenomenon_time)` rather than
 * the hypertable chunk catalog. The composite index
 * `(datastream_id, phenomenon_time DESC)` plus the chunk pruner
 * answers both extremes in the millisecond range on the testbed scale;
 * the chunk-catalog path requires a `_timescaledb_catalog` dependency
 * we deliberately avoid (ADR-0020). The `by_day_last_7` aggregation
 * uses TimescaleDB's `time_bucket('1 day', phenomenon_time)`,
 * inheriting the same chunk-pruning advantage.
 *
 * All queries are parameter-bound. No user input flows into this
 * endpoint — the request carries no query string the controller reads.
 */
final readonly class StatsController
{
    /**
     * Observation count threshold above which we switch from
     * `SELECT count(*)` to the `pg_class.reltuples::bigint` planner
     * estimate. Documented in ADR-0020.
     *
     * 1_000_000 was chosen because the testbed dataset is sized in the
     * tens of millions of observations and `count(*)` on a hypertable
     * starts to feel slow (~hundreds of ms) somewhere around a few
     * million rows. The threshold can be lowered in tests via
     * `config('sensorthings.stats.observations_approximation_threshold')`
     * without redeploying.
     */
    private const int OBSERVATIONS_APPROXIMATION_THRESHOLD = 1_000_000;

    public function __construct(
        private ConnectionResolverInterface $connections,
    ) {}

    public function __invoke(): JsonResponse
    {
        $connection = $this->connections->connection($this->configuredConnection());

        $observationCount = $this->observationCount($connection);
        $observationBounds = $this->observationBounds($connection);
        $observationByDay = $this->observationsByDayLast7($connection);

        $body = [
            'computed_at' => new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'counts' => [
                'things' => $this->exactCount($connection, 'things'),
                'locations' => $this->exactCount($connection, 'locations'),
                'historical_locations' => $this->exactCount($connection, 'historical_locations'),
                'sensors' => $this->exactCount($connection, 'sensors'),
                'observed_properties' => $this->exactCount($connection, 'observed_properties'),
                'datastreams' => $this->exactCount($connection, 'datastreams'),
                'observations' => $observationCount['value'],
                'features_of_interest' => $this->exactCount($connection, 'features_of_interest'),
            ],
            'observations_approximate' => $observationCount['approximate'],
            'observations' => [
                'earliest_phenomenon_time' => $observationBounds['min'],
                'latest_phenomenon_time' => $observationBounds['max'],
                'by_day_last_7' => $observationByDay,
            ],
        ];

        return new JsonResponse(
            data: $body,
            status: 200,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * Exact row count for one of the seven non-hypertable entity tables.
     * Every caller passes a literal table name from a closed set — see
     * {@see __invoke} — so a static-analyser sees the value of `$table`
     * as a literal `'things'|'locations'|...` union, never user input
     * (R5). The selectOne null fallback only ever fires if Postgres
     * returns no row for `count(*)`, which is not part of the planner
     * contract; treat the unreachable branch as a safety net so the
     * call site does not have to guard.
     */
    private function exactCount(ConnectionInterface $connection, string $table): int
    {
        /** @var object{c: int|string}|null $row */
        $row = $connection->selectOne("SELECT count(*) AS c FROM {$table}");

        return $row === null ? 0 : (int) $row->c;
    }

    /**
     * Count for `observations` with approximation fallback above the
     * threshold. Returns the chosen value plus a flag the caller
     * surfaces as `observations_approximate` so a portal can show
     * "~4.2M" vs "4_218_394".
     *
     * @return array{value: int, approximate: bool}
     */
    private function observationCount(ConnectionInterface $connection): array
    {
        $threshold = $this->approximationThreshold();

        /** @var object{c: int|string}|null $row */
        $row = $connection->selectOne('SELECT count(*) AS c FROM observations');
        $exact = $row === null ? 0 : (int) $row->c;

        if ($exact <= $threshold) {
            return ['value' => $exact, 'approximate' => false];
        }

        // reason: above the threshold, prefer the planner's reltuples
        // estimate. autovacuum keeps reltuples within roughly one cycle
        // of reality on a healthy install — minutes of lag, acceptable
        // for a dashboard count (ADR-0020). The hypertable's parent
        // relation always carries its own reltuples value populated by
        // the chunk merges, so a direct lookup on `observations` is
        // correct without walking the chunk catalogue.
        /** @var object{c: int|string}|null $approx */
        $approx = $connection->selectOne(
            "SELECT reltuples::bigint AS c FROM pg_class WHERE relname = 'observations'"
        );
        $value = $approx === null ? $exact : (int) $approx->c;

        return ['value' => $value, 'approximate' => true];
    }

    /**
     * Earliest / latest `phenomenon_time` across all chunks. Both
     * extremes are answered by Postgres' index-only min/max scan on
     * the composite `(datastream_id, phenomenon_time DESC)` index plus
     * TimescaleDB's chunk pruning — `O(chunks)` in the worst case,
     * milliseconds in practice on the testbed scale.
     *
     * @return array{min: ?string, max: ?string}
     */
    private function observationBounds(ConnectionInterface $connection): array
    {
        /** @var object{min_ts: ?string, max_ts: ?string}|null $row */
        $row = $connection->selectOne(
            'SELECT MIN(phenomenon_time) AS min_ts, MAX(phenomenon_time) AS max_ts FROM observations'
        );

        if ($row === null) {
            return ['min' => null, 'max' => null];
        }

        return [
            'min' => $this->normaliseTimestamp($row->min_ts),
            'max' => $this->normaliseTimestamp($row->max_ts),
        ];
    }

    /**
     * Per-day Observation counts for the last seven days, oldest-first
     * to match the spec §2.2 example block. The bucket grid is built
     * with `generate_series` and LEFT JOINed onto the
     * `time_bucket('1 day', phenomenon_time)` aggregation so days with
     * zero observations still appear in the response — the spec
     * guarantees exactly seven days, not "up to seven non-empty days".
     *
     * @return list<array{day: string, count: int}>
     */
    private function observationsByDayLast7(ConnectionInterface $connection): array
    {
        // reason: the grid starts at "today minus 6 UTC days, truncated
        // to midnight" and emits 7 daily buckets, finishing at today's
        // UTC midnight. `time_bucket('1 day', ...)` on the observation
        // side bins phenomenon_time on the same UTC midnight grid; the
        // join key is the bucket start. Postgres `date_trunc('day',
        // now() AT TIME ZONE 'UTC')` gives the same midnight, so the
        // join lines up bit-exactly.
        $sql = <<<'SQL'
            WITH grid AS (
                SELECT generate_series(
                    date_trunc('day', (now() AT TIME ZONE 'UTC')) - INTERVAL '6 days',
                    date_trunc('day', (now() AT TIME ZONE 'UTC')),
                    INTERVAL '1 day'
                ) AS day
            ),
            buckets AS (
                SELECT
                    time_bucket('1 day', phenomenon_time) AS bucket,
                    count(*) AS c
                FROM observations
                WHERE phenomenon_time >= (now() - INTERVAL '7 days')
                GROUP BY 1
            )
            SELECT
                to_char(grid.day, 'YYYY-MM-DD') AS day,
                coalesce(buckets.c, 0)::bigint AS c
            FROM grid
            LEFT JOIN buckets ON date_trunc('day', buckets.bucket AT TIME ZONE 'UTC') = grid.day
            ORDER BY grid.day ASC
            SQL;

        /** @var list<object{day: string, c: int|string}> $rows */
        $rows = $connection->select($sql);

        $result = [];
        foreach ($rows as $row) {
            $result[] = [
                'day' => $row->day,
                'count' => (int) $row->c,
            ];
        }

        return $result;
    }

    /**
     * Format a Postgres-returned timestamp string as the ISO-8601 UTC
     * shape used by the rest of the response. Returns `null` when the
     * value is missing — e.g. on an empty `observations` table where
     * `MIN/MAX(phenomenon_time)` returns `NULL`. A non-empty but
     * unparseable value bubbles the DateTimeImmutable parse failure
     * to the exception renderer (UnexpectedException → 500); we
     * deliberately do not swallow it because that would mask a
     * Postgres-side surprise behind a silent `null`.
     */
    private function normaliseTimestamp(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return new DateTimeImmutable($value)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');
    }

    private function configuredConnection(): string
    {
        $value = config('sensorthings.connection', 'pgsql_sta');

        return is_string($value) && $value !== '' ? $value : 'pgsql_sta';
    }

    private function approximationThreshold(): int
    {
        $value = config(
            'sensorthings.stats.observations_approximation_threshold',
            self::OBSERVATIONS_APPROXIMATION_THRESHOLD,
        );

        return is_int($value) && $value >= 0
            ? $value
            : self::OBSERVATIONS_APPROXIMATION_THRESHOLD;
    }
}
