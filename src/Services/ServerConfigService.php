<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services;

use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * Effective-config reader + runtime-override writer for `GET|POST /v1.1/config`.
 *
 * Implements §9 of `docs/management-api-spec.md`. Two responsibilities:
 *
 *  - {@see effective()} builds the snake_case mirror of `config/sensorthings.php`
 *    that the management portal's Config-tab consumes, overlaying any persisted
 *    runtime overrides from the `server_config_overrides` table on top of the
 *    file defaults. The shape is contract-pinned against the portal's
 *    `serverConfigSchemas.ts` / `serverConfig.ts` normaliser.
 *
 *  - {@see applyPatch()} validates a sparse JSON patch, clamps each value into
 *    its documented range (rather than rejecting out-of-range input), rejects
 *    unknown and immutable (deploy-time) keys, and persists the editable leaves
 *    so the next {@see effective()} read reflects them without a server restart.
 *
 * Only `pagination`, `odata`, `bulk` and the `conformance.enabled_scenarios` /
 * `conformance.schedule` leaves are runtime-editable. Everything else
 * (`route_prefix`, `connection`, `auth_middleware`, `middleware`, `gates`,
 * `extensions_required`, `conformance.server_url`, `conformance.oracle_url`,
 * `tenancy`) reflects deploy-time wiring and is read-only — a patch that
 * touches it is rejected with a 400 OGC error envelope.
 */
final readonly class ServerConfigService
{
    /**
     * Inclusive clamp bounds for each editable integer leaf, keyed by the
     * dotted config path. Mirrors the `minimum`/`maximum` annotations in the
     * portal's `serverConfigSchemas.ts` so the two ends agree on the envelope.
     *
     * @var array<string, array{min: int, max: int}>
     */
    private const array INT_BOUNDS = [
        'pagination.default_top' => ['min' => 1, 'max' => 1_000],
        'pagination.max_top' => ['min' => 1, 'max' => 100_000],
        'odata.expand_max_depth' => ['min' => 1, 'max' => 5],
        'odata.expand_default_top' => ['min' => 1, 'max' => 1_000],
        'bulk.max_payload_bytes' => ['min' => 1_024, 'max' => 33_554_432],
        'bulk.max_items' => ['min' => 1, 'max' => 10_000],
    ];

    public function __construct(
        private Config $config,
        private ServerConfigOverrideStore $overrides,
    ) {}

    /**
     * Build the snake_case effective-config snapshot — file defaults with the
     * persisted runtime overrides layered on top.
     *
     * @return array<string, mixed>
     */
    public function effective(): array
    {
        $overrides = $this->overrides->all();

        $pagination = [
            'default_top' => $this->intLeaf('pagination.default_top', $overrides, 100),
            'max_top' => $this->intLeaf('pagination.max_top', $overrides, 10_000),
        ];
        $odata = [
            'expand_max_depth' => $this->intLeaf('odata.expand_max_depth', $overrides, 2),
            'expand_default_top' => $this->intLeaf('odata.expand_default_top', $overrides, 100),
        ];
        $bulk = [
            'max_payload_bytes' => $this->intLeaf('bulk.max_payload_bytes', $overrides, 1_048_576),
            'max_items' => $this->intLeaf('bulk.max_items', $overrides, 1_000),
        ];

        return [
            'route_prefix' => $this->stringConfig('sensorthings.route_prefix', 'v1.1'),
            'connection' => $this->connectionBlock(),
            'auth_middleware' => $this->stringConfig('sensorthings.auth_middleware', 'auth:sanctum'),
            'middleware' => $this->stringListConfig('sensorthings.middleware'),
            'gates' => [
                'read' => $this->stringConfig('sensorthings.gates.read', 'sta.read'),
                'write' => $this->stringConfig('sensorthings.gates.write', 'sta.write'),
            ],
            'pagination' => $pagination,
            'odata' => $odata,
            'bulk' => $bulk,
            'links' => [
                'base_url' => $this->nullableStringConfig('sensorthings.links.base_url'),
            ],
            'extensions_required' => $this->stringListConfig('sensorthings.extensions_required'),
            'conformance' => [
                'server_url' => $this->nullableStringConfig('sensorthings.conformance.server_url'),
                'oracle_url' => $this->nullableStringConfig('sensorthings.conformance.oracle_url'),
                'enabled_scenarios' => $this->scenarioLeaf($overrides),
                'schedule' => $this->scheduleLeaf($overrides),
            ],
            'tenancy' => [
                'schema_per_license' => (bool) $this->config->get('sensorthings.tenancy.schema_per_license', false),
                'default_schema' => $this->stringConfig('sensorthings.tenancy.default_schema', 'public'),
            ],
            'retention' => [
                'observations_days' => $this->nullableIntConfig('sensorthings.retention.observations_days'),
            ],
        ];
    }

    /**
     * Validate + clamp a sparse patch, persist the editable leaves, and return
     * the fresh effective snapshot. Unknown top-level keys, immutable
     * deploy-time keys, and structurally invalid bodies raise a 400.
     *
     * @param array<string, mixed> $patch
     * @return array<string, mixed>
     */
    public function applyPatch(array $patch): array
    {
        $this->rejectImmutableKeys($patch);

        /** @var array<string, mixed> $leaves Dotted path => clamped value to upsert. */
        $leaves = [];

        if (array_key_exists('pagination', $patch)) {
            $this->collectIntBlock('pagination', $patch['pagination'], ['default_top', 'max_top'], $leaves);
        }
        if (array_key_exists('odata', $patch)) {
            $this->collectIntBlock('odata', $patch['odata'], ['expand_max_depth', 'expand_default_top'], $leaves);
        }
        if (array_key_exists('bulk', $patch)) {
            $this->collectIntBlock('bulk', $patch['bulk'], ['max_payload_bytes', 'max_items'], $leaves);
        }
        if (array_key_exists('conformance', $patch)) {
            $this->collectConformanceBlock($patch['conformance'], $leaves);
        }

        foreach ($leaves as $key => $value) {
            $this->overrides->put($key, $value);
        }

        return $this->effective();
    }

    /**
     * Reject a patch that touches a top-level key that is unknown or
     * deploy-time-only. `conformance` is allowed at the top level but its
     * non-editable leaves are filtered in {@see collectConformanceBlock}.
     *
     * @param array<string, mixed> $patch
     */
    private function rejectImmutableKeys(array $patch): void
    {
        $editable = ['pagination', 'odata', 'bulk', 'conformance'];

        foreach (array_keys($patch) as $key) {
            if (! in_array($key, $editable, true)) {
                throw BadRequestException::invalidQuery(
                    "Config key '{$key}' is read-only or unknown; only pagination, odata, bulk and conformance are runtime-editable.",
                    target: $key,
                );
            }
        }
    }

    /**
     * Validate one integer block (`pagination`/`odata`/`bulk`), clamping each
     * present leaf into its bound. A non-array block or a non-integer leaf is a
     * structural error → 400; an out-of-range integer is clamped, not rejected.
     *
     * @param list<string> $allowed
     * @param array<string, mixed> $leaves
     */
    private function collectIntBlock(string $block, mixed $value, array $allowed, array &$leaves): void
    {
        if (! is_array($value)) {
            throw BadRequestException::invalidQuery(
                "Config block '{$block}' must be an object.",
                target: $block,
            );
        }

        foreach ($value as $leaf => $raw) {
            if (! is_string($leaf) || ! in_array($leaf, $allowed, true)) {
                throw BadRequestException::invalidQuery(
                    "Unknown key '{$leaf}' in config block '{$block}'.",
                    target: "{$block}.".(is_string($leaf) ? $leaf : '?'),
                );
            }
            if (! is_int($raw)) {
                // reason: a numeric string is coerced (the ANT trigger sends a
                // JSON-encoded patch whose ints survive as ints, but a portal
                // form field can arrive as "100"). A non-numeric value is a
                // genuine type error → 400.
                if (is_string($raw) && $raw !== '' && ctype_digit(ltrim($raw, '-'))) {
                    $raw = (int) $raw;
                } else {
                    throw BadRequestException::invalidQuery(
                        "Config value '{$block}.{$leaf}' must be an integer.",
                        target: "{$block}.{$leaf}",
                    );
                }
            }

            $leaves["{$block}.{$leaf}"] = $this->clampInt("{$block}.{$leaf}", $raw);
        }
    }

    /**
     * Validate the conformance block. Only `enabled_scenarios` (list of
     * non-empty strings) and `schedule` (cron string or null) are editable;
     * `server_url` / `oracle_url` are deploy-time and rejected.
     *
     * @param array<string, mixed> $leaves
     */
    private function collectConformanceBlock(mixed $value, array &$leaves): void
    {
        if (! is_array($value)) {
            throw BadRequestException::invalidQuery(
                "Config block 'conformance' must be an object.",
                target: 'conformance',
            );
        }

        foreach (array_keys($value) as $leaf) {
            if (! in_array($leaf, ['enabled_scenarios', 'schedule'], true)) {
                throw BadRequestException::invalidQuery(
                    "Config value 'conformance.{$leaf}' is read-only or unknown; only enabled_scenarios and schedule are editable.",
                    target: "conformance.{$leaf}",
                );
            }
        }

        if (array_key_exists('enabled_scenarios', $value)) {
            $leaves['conformance.enabled_scenarios'] = $this->normaliseScenarios($value['enabled_scenarios']);
        }
        if (array_key_exists('schedule', $value)) {
            $leaves['conformance.schedule'] = $this->normaliseSchedule($value['schedule']);
        }
    }

    /**
     * Coerce `enabled_scenarios` into a clean list of non-empty, de-duplicated
     * strings. The server keeps the contract loose — it does not pin the values
     * against the scenario catalogue (the portal validates names UI-side), so
     * out-of-catalogue strings are dropped rather than rejected (clamping).
     *
     * @return list<string>
     */
    private function normaliseScenarios(mixed $value): array
    {
        if (! is_array($value)) {
            throw BadRequestException::invalidQuery(
                "Config value 'conformance.enabled_scenarios' must be an array of scenario names.",
                target: 'conformance.enabled_scenarios',
            );
        }

        $out = [];
        foreach ($value as $entry) {
            if (is_string($entry)) {
                $trimmed = trim($entry);
                if ($trimmed !== '' && ! in_array($trimmed, $out, true)) {
                    $out[] = $trimmed;
                }
            }
        }

        return $out;
    }

    /**
     * Validate `conformance.schedule`. `null` or an empty string clears the
     * schedule; a non-empty value must be a 5-field cron expression. A
     * malformed cron is a genuine syntax error (not an out-of-range scalar) so
     * it is rejected with a 400 rather than silently clamped.
     */
    private function normaliseSchedule(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (! is_string($value)) {
            throw BadRequestException::invalidQuery(
                "Config value 'conformance.schedule' must be a cron string or null.",
                target: 'conformance.schedule',
            );
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return null;
        }

        if (! $this->isCronExpression($trimmed)) {
            throw BadRequestException::invalidQuery(
                "Config value 'conformance.schedule' must be a 5-field cron expression (e.g. '0 4 * * *').",
                target: 'conformance.schedule',
            );
        }

        return $trimmed;
    }

    /**
     * Lightweight 5-field cron validation. Accepts the standard
     * `minute hour day-of-month month day-of-week` grammar with `*`, ranges,
     * lists, and step (`/`) syntax. Deliberately not a full parser — it guards
     * against obvious garbage so a bad value never reaches the host scheduler.
     */
    private function isCronExpression(string $expression): bool
    {
        $fields = preg_split('/\s+/', $expression);
        if ($fields === false || count($fields) !== 5) {
            return false;
        }

        return array_all($fields, fn ($field): bool => preg_match('/^[0-9*\/,\-]+$/', (string) $field) === 1);
    }

    private function clampInt(string $key, int $value): int
    {
        $bounds = self::INT_BOUNDS[$key] ?? null;
        if ($bounds === null) {
            return $value;
        }

        return max($bounds['min'], min($bounds['max'], $value));
    }

    /**
     * Resolve an integer leaf — persisted override clamped into range, else the
     * file default clamped into range. Clamping the default too keeps the
     * advertised value honest if a host publishes an out-of-range default.
     *
     * @param array<string, mixed> $overrides
     */
    private function intLeaf(string $key, array $overrides, int $default): int
    {
        if (array_key_exists($key, $overrides) && is_int($overrides[$key])) {
            return $this->clampInt($key, $overrides[$key]);
        }

        $configKey = 'sensorthings.'.$key;
        $value = $this->config->get($configKey, $default);
        $resolved = is_int($value) ? $value : $default;

        return $this->clampInt($key, $resolved);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return list<string>
     */
    private function scenarioLeaf(array $overrides): array
    {
        $override = $overrides['conformance.enabled_scenarios'] ?? null;
        if (is_array($override)) {
            return $this->normaliseScenarios($override);
        }

        $value = $this->config->get('sensorthings.conformance.enabled_scenarios', []);

        return is_array($value) ? $this->normaliseScenarios($value) : [];
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function scheduleLeaf(array $overrides): ?string
    {
        if (array_key_exists('conformance.schedule', $overrides)) {
            $value = $overrides['conformance.schedule'];

            return is_string($value) && $value !== '' ? $value : null;
        }

        $value = $this->config->get('sensorthings.conformance.schedule');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * Resolve the `connection` block. The file config stores only the
     * connection name; the driver is read from the host's `database.connections`
     * map so the portal can render `{ name, driver }` per the spec shape.
     *
     * @return array{name: string, driver: ?string}
     */
    private function connectionBlock(): array
    {
        $name = $this->stringConfig('sensorthings.connection', 'pgsql_sta');
        $driver = $this->config->get("database.connections.{$name}.driver");

        return [
            'name' => $name,
            'driver' => is_string($driver) && $driver !== '' ? $driver : null,
        ];
    }

    private function stringConfig(string $key, string $default): string
    {
        $value = $this->config->get($key, $default);

        return is_string($value) && $value !== '' ? $value : $default;
    }

    private function nullableStringConfig(string $key): ?string
    {
        $value = $this->config->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function nullableIntConfig(string $key): ?int
    {
        $value = $this->config->get($key);

        return is_int($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    private function stringListConfig(string $key): array
    {
        $value = $this->config->get($key, []);
        if (! is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $entry) {
            if (is_string($entry)) {
                $out[] = $entry;
            }
        }

        return $out;
    }
}
