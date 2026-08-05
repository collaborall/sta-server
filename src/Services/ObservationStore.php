<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services;

use Collaborall\TestbedSensordataServer\Entities\Observation;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;
use JsonException;

/**
 * TimescaleDB-aware persistence service for Observations.
 *
 * Implements OGC 15-078r6 § 8.2.7 storage semantics on top of the
 * TimescaleDB hypertable created by the
 * `2026_05_19_000800_create_observations_table.php` migration (ADR-0011).
 *
 * The single-row insert/update/delete code paths defer to Eloquent on the
 * `Observation` model because Eloquent's composite-PK behaviour is fine
 * for our case (`id` is unique via the dedicated sequence). The bulk
 * insert helper bypasses Eloquent because the bulk-POST endpoint
 * (Could-Have, separate ticket) needs raw INSERT throughput unconstrained
 * by per-row Eloquent overhead.
 *
 * `result` is serialised as raw JSON because OGC § 8.2.7 admits any JSON
 * value — including scalars and arrays — and the JsonObject cast would
 * coerce scalars into Maps. The bulk helper json_encodes scalars literally
 * (`5`, `"high"`) and the single-row paths rely on Eloquent's default
 * JSON encoding for the column.
 */
final readonly class ObservationStore
{
    public function __construct(
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Bulk insert a list of Observations. Returns the count of inserted
     * rows. The caller is responsible for FK validation; this helper
     * trusts its input.
     *
     * Each entry must carry: `datastream_id`, `feature_of_interest_id`,
     * `phenomenon_time` (DateTimeInterface), `result` (mixed JSON), and
     * optionally `result_time`, `result_quality`, `parameters`.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @throws JsonException when a `result` payload cannot be JSON-encoded
     */
    public function bulkInsert(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $now = (new DateTimeImmutable)->format(DateTimeInterface::ATOM);
        $payload = [];

        foreach ($rows as $row) {
            $datastreamRaw = $row['datastream_id'] ?? 0;
            $foiRaw = $row['feature_of_interest_id'] ?? 0;
            $phenomenon = $row['phenomenon_time'] ?? null;
            $resultTime = $row['result_time'] ?? null;

            $payload[] = [
                'datastream_id' => is_int($datastreamRaw) ? $datastreamRaw : (int) (is_numeric($datastreamRaw) ? $datastreamRaw : 0),
                'feature_of_interest_id' => is_int($foiRaw) ? $foiRaw : (int) (is_numeric($foiRaw) ? $foiRaw : 0),
                'phenomenon_time' => $phenomenon instanceof DateTimeInterface
                    ? $phenomenon->format(DateTimeInterface::ATOM)
                    : (is_string($phenomenon) ? $phenomenon : ''),
                'result_time' => $resultTime instanceof DateTimeInterface
                    ? $resultTime->format(DateTimeInterface::ATOM)
                    : (is_string($resultTime) ? $resultTime : null),
                'result' => json_encode($row['result'] ?? null, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'result_quality' => isset($row['result_quality'])
                    ? json_encode($row['result_quality'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    : null,
                'parameters' => isset($row['parameters'])
                    ? json_encode($row['parameters'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                    : null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $this->connection()->table('observations')->insert($payload);

        return count($payload);
    }

    /**
     * Return Observations filtered by a time window on `phenomenon_time`.
     * The hypertable's chunk-pruning logic kicks in automatically when the
     * window is bounded.
     *
     * @return Collection<int, Observation>
     */
    public function byDatastreamInWindow(int $datastreamId, DateTimeInterface $start, DateTimeInterface $end): Collection
    {
        return Observation::query()
            ->where('datastream_id', $datastreamId)
            ->whereBetween('phenomenon_time', [
                $start->format(DateTimeInterface::ATOM),
                $end->format(DateTimeInterface::ATOM),
            ])
            ->orderByDesc('phenomenon_time')
            ->get();
    }

    private function connection(): ConnectionInterface
    {
        return $this->connections->connection('pgsql_sta');
    }
}
