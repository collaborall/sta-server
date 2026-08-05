<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services;

/**
 * Persistence boundary for the runtime-editable server-config overrides.
 *
 * Splitting the store behind an interface lets {@see ServerConfigService}'s
 * validation / clamping / shape logic be unit-tested with an in-memory double,
 * while the production path ({@see EloquentServerConfigOverrideStore}) talks to
 * the `server_config_overrides` table on `pgsql_sta`.
 *
 * Keys are dotted config paths (`pagination.max_top`, `conformance.schedule`);
 * values are the JSON-decodable scalars/lists persisted for each leaf.
 */
interface ServerConfigOverrideStore
{
    /**
     * Every persisted override as a dotted-path => value map.
     *
     * @return array<string, mixed>
     */
    public function all(): array;

    /**
     * Upsert one leaf, replacing any existing value for the same key.
     */
    public function put(string $key, mixed $value): void;
}
