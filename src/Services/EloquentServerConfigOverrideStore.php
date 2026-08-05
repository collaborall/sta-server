<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services;

use Collaborall\TestbedSensordataServer\Entities\ServerConfigOverride;

/**
 * Production {@see ServerConfigOverrideStore} backed by the
 * `server_config_overrides` table on `pgsql_sta`.
 *
 * One row per overridden leaf, keyed on the dotted config path. {@see put()}
 * upserts on the key so a sparse PATCH touches only the leaves it changes and
 * two single-leaf writes never clobber each other.
 */
final readonly class EloquentServerConfigOverrideStore implements ServerConfigOverrideStore
{
    public function all(): array
    {
        $out = [];

        /** @var list<ServerConfigOverride> $rows */
        $rows = ServerConfigOverride::query()->get()->all();
        foreach ($rows as $row) {
            $out[$row->key] = $row->value;
        }

        return $out;
    }

    public function put(string $key, mixed $value): void
    {
        ServerConfigOverride::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );
    }
}
