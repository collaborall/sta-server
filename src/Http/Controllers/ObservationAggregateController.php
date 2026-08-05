<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Observation aggregation (downsampling) endpoint for charting clients.
 *
 * Implements §10 of `docs/management-api-spec.md`. Exposes
 * `GET /v1.1/observations/aggregate` which buckets a time window into
 * fixed-width intervals and returns per-bucket `avg`/`min`/`max`/`count`
 * for one or more Datastreams.
 *
 * Why this is NOT an OGC route (ADR-0022): aggregation is not part of the
 * OGC SensorThings API Part 1 conformance classes — the spec mandates only
 * `$filter`/`$orderby`/`$top`/`$skip`/`$count`/`$select`/`$expand` and never
 * defines server-side `$apply`/`groupby`. Exposing aggregation under the
 * `Observations` entity set would pollute the conformance surface the
 * `sta:conformance` runner diffs against the reference server. It therefore lives beside
 * `/stats` and `/health` as a portal-facing management extension, behind the
 * same `sta.read` gate.
 *
 * The heavy lifting is one TimescaleDB `time_bucket('<interval>',
 * phenomenon_time)` GROUP BY, which rides the composite
 * `(datastream_id, phenomenon_time DESC)` index and the hypertable chunk
 * pruner — the database downsamples, the client never sees raw rows.
 *
 * Interval selection follows the Grafana `$__interval` model: the caller
 * passes a target bucket count (`buckets`, default from config) and the
 * server derives the bucket width from `(until - since) / buckets`, snapped
 * up to a "nice" interval so bucket edges land on clock boundaries. An
 * explicit `interval` (seconds) overrides the derivation but is rejected
 * when it would exceed `aggregate.max_buckets`.
 *
 * `result` is stored uncast as JSONB (ADR-0011). Only rows whose result is a
 * JSON number participate in `avg`/`min`/`max` — non-numeric streams (vector
 * or string results) yield an empty bucket list rather than a cast error.
 */
final readonly class ObservationAggregateController
{
    /**
     * Snap ladder for derived intervals, in seconds. The derived raw width
     * is rounded UP to the smallest ladder value that is >= it, so bucket
     * edges fall on clock-friendly boundaries (…30s, 1m, 5m, 1h, 1d, 1w…).
     * Values above the ladder fall back to the largest entry.
     *
     * @var list<int>
     */
    private const array INTERVAL_LADDER = [
        1, 5, 10, 15, 30,
        60, 120, 300, 600, 900, 1_800,
        3_600, 7_200, 10_800, 21_600, 43_200,
        86_400, 604_800, 2_592_000,
    ];

    public function __construct(
        private ConnectionResolverInterface $connections,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $datastreamIds = $this->resolveDatastreamIds($request);
        [$since, $until, $windowSeconds] = $this->resolveWindow($request);
        $intervalSeconds = $this->resolveIntervalSeconds($request, $windowSeconds);

        $connection = $this->connections->connection($this->configuredConnection());
        $series = $this->aggregate($connection, $datastreamIds, $since, $until, $intervalSeconds);

        $body = [
            'computed_at' => new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'since' => $since,
            'until' => $until,
            'interval_seconds' => $intervalSeconds,
            'bucket_count' => (int) ceil($windowSeconds / $intervalSeconds),
            'series' => $series,
        ];

        return new JsonResponse(
            data: $body,
            status: 200,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        );
    }

    /**
     * Run the bucketed aggregation across all requested datastreams in one
     * grouped query, then re-key into per-stream series in the requested
     * order so a stream with no numeric observations still appears with an
     * empty bucket list.
     *
     * @param list<int> $datastreamIds
     * @return list<array{datastream_id: int, buckets: list<array{bucket: string, avg: float, min: float, max: float, count: int}>}>
     */
    private function aggregate(
        ConnectionInterface $connection,
        array $datastreamIds,
        string $since,
        string $until,
        int $intervalSeconds,
    ): array {
        $placeholders = implode(', ', array_fill(0, count($datastreamIds), '?'));

        // reason: every binding is positional and matches the textual order
        // of the `?` markers — interval (SELECT), since + until (WHERE),
        // then the datastream id list (IN). `jsonb_typeof(result) = 'number'`
        // is the guard that keeps the `::numeric` cast from blowing up on
        // vector/string results (ADR-0011 keeps `result` uncast).
        $sql = <<<SQL
            SELECT
                datastream_id,
                time_bucket(?::interval, phenomenon_time) AS bucket,
                avg((result #>> '{}')::numeric) AS avg,
                min((result #>> '{}')::numeric) AS min,
                max((result #>> '{}')::numeric) AS max,
                count(*) AS n
            FROM observations
            WHERE phenomenon_time >= ?
              AND phenomenon_time < ?
              AND datastream_id IN ({$placeholders})
              AND jsonb_typeof(result) = 'number'
            GROUP BY datastream_id, bucket
            ORDER BY datastream_id, bucket
            SQL;

        /** @var list<object{datastream_id: int|string, bucket: string, avg: float|string|null, min: float|string|null, max: float|string|null, n: int|string}> $rows */
        $rows = $connection->select($sql, [
            $intervalSeconds.' seconds',
            $since,
            $until,
            ...$datastreamIds,
        ]);

        /** @var array<int, list<array{bucket: string, avg: float, min: float, max: float, count: int}>> $byStream */
        $byStream = [];
        foreach ($datastreamIds as $id) {
            $byStream[$id] = [];
        }
        foreach ($rows as $row) {
            $byStream[(int) $row->datastream_id][] = [
                'bucket' => $this->normaliseTimestamp($row->bucket),
                'avg' => (float) $row->avg,
                'min' => (float) $row->min,
                'max' => (float) $row->max,
                'count' => (int) $row->n,
            ];
        }

        $series = [];
        foreach ($datastreamIds as $id) {
            $series[] = [
                'datastream_id' => $id,
                'buckets' => $byStream[$id],
            ];
        }

        return $series;
    }

    /**
     * Parse + validate the required `datastreams` query option — a
     * comma-separated list of positive integers, bounded by
     * `aggregate.max_datastreams`.
     *
     * @return list<int>
     */
    private function resolveDatastreamIds(Request $request): array
    {
        $raw = $request->query('datastreams');
        if (! is_string($raw) || trim($raw) === '') {
            throw BadRequestException::invalidQuery(
                "Query option 'datastreams' is required: a comma-separated list of Datastream ids.",
                target: 'datastreams',
            );
        }

        $ids = [];
        foreach (explode(',', $raw) as $part) {
            $token = trim($part);
            if ($token === '' || ! ctype_digit($token)) {
                throw BadRequestException::invalidQuery(
                    "Query option 'datastreams' must be a comma-separated list of positive integers.",
                    target: 'datastreams',
                );
            }
            $ids[] = (int) $token;
        }

        // Dedupe while preserving first-seen order.
        $ids = array_values(array_unique($ids));

        $max = $this->intConfig('sensorthings.aggregate.max_datastreams', 20);
        if (count($ids) > $max) {
            throw BadRequestException::invalidQuery(
                "Query option 'datastreams' accepts at most {$max} ids per request.",
                target: 'datastreams',
            );
        }

        return $ids;
    }

    /**
     * Parse + validate the required `since` / `until` window. Both are
     * ISO-8601 instants; `since` must be strictly before `until`. Returns
     * the normalised UTC ISO strings plus the window length in seconds.
     *
     * @return array{0: string, 1: string, 2: int}
     */
    private function resolveWindow(Request $request): array
    {
        $since = $this->parseInstant($request->query('since'), 'since');
        $until = $this->parseInstant($request->query('until'), 'until');

        $windowSeconds = $until->getTimestamp() - $since->getTimestamp();
        if ($windowSeconds <= 0) {
            throw BadRequestException::invalidQuery(
                "Query option 'since' must be strictly before 'until'.",
                target: 'since',
            );
        }

        return [
            $since->format('Y-m-d\TH:i:s\Z'),
            $until->format('Y-m-d\TH:i:s\Z'),
            $windowSeconds,
        ];
    }

    private function parseInstant(mixed $raw, string $option): DateTimeImmutable
    {
        if (! is_string($raw) || trim($raw) === '') {
            throw BadRequestException::invalidQuery(
                "Query option '{$option}' is required and must be an ISO-8601 timestamp.",
                target: $option,
            );
        }

        try {
            return new DateTimeImmutable($raw)->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable $e) {
            throw BadRequestException::invalidQuery(
                "Query option '{$option}' is not a valid ISO-8601 timestamp.",
                target: $option,
                previous: $e,
            );
        }
    }

    /**
     * Resolve the bucket width in seconds. An explicit `interval` (positive
     * integer seconds) wins but is rejected when it would fan the window
     * into more than `aggregate.max_buckets` buckets. Otherwise the width is
     * derived from a target bucket count (`buckets`, default from config)
     * and snapped up to the {@see INTERVAL_LADDER}.
     */
    private function resolveIntervalSeconds(Request $request, int $windowSeconds): int
    {
        $explicit = $request->query('interval');
        if (is_string($explicit) && trim($explicit) !== '') {
            $token = trim($explicit);
            if (! ctype_digit($token) || (int) $token === 0) {
                throw BadRequestException::invalidQuery(
                    "Query option 'interval' must be a positive integer number of seconds.",
                    target: 'interval',
                );
            }
            $interval = (int) $token;
            $maxBuckets = $this->intConfig('sensorthings.aggregate.max_buckets', 5_000);
            if ((int) ceil($windowSeconds / $interval) > $maxBuckets) {
                throw BadRequestException::invalidQuery(
                    "Query option 'interval' is too small for this window: it would exceed the {$maxBuckets}-bucket limit. Widen the interval or narrow the window.",
                    target: 'interval',
                );
            }

            return $interval;
        }

        $target = $request->query('buckets');
        $targetBuckets = $this->intConfig('sensorthings.aggregate.default_buckets', 500);
        if (is_string($target) && trim($target) !== '') {
            $token = trim($target);
            if (! ctype_digit($token) || (int) $token === 0) {
                throw BadRequestException::invalidQuery(
                    "Query option 'buckets' must be a positive integer.",
                    target: 'buckets',
                );
            }
            $maxBuckets = $this->intConfig('sensorthings.aggregate.max_buckets', 5_000);
            $targetBuckets = min((int) $token, $maxBuckets);
        }

        $raw = (int) ceil($windowSeconds / $targetBuckets);

        return $this->snapInterval(max(1, $raw));
    }

    /**
     * Round a raw second-count up to the smallest ladder value that is at
     * least as large, falling back to the largest ladder entry.
     */
    private function snapInterval(int $rawSeconds): int
    {
        foreach (self::INTERVAL_LADDER as $step) {
            if ($step >= $rawSeconds) {
                return $step;
            }
        }

        return self::INTERVAL_LADDER[count(self::INTERVAL_LADDER) - 1];
    }

    /**
     * Format a Postgres timestamptz string as ISO-8601 UTC, matching the
     * shape the rest of the management API emits. Mirrors
     * {@see StatsController::normaliseTimestamp} but never receives null —
     * a grouped bucket always has a concrete start instant.
     */
    private function normaliseTimestamp(string $value): string
    {
        return new DateTimeImmutable($value)
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d\TH:i:s\Z');
    }

    private function configuredConnection(): string
    {
        $value = config('sensorthings.connection', 'pgsql_sta');

        return is_string($value) && $value !== '' ? $value : 'pgsql_sta';
    }

    private function intConfig(string $key, int $default): int
    {
        $value = config($key, $default);

        return is_int($value) && $value > 0 ? $value : $default;
    }
}
