<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Services\ServerConfigOverrideStore;
use Collaborall\TestbedSensordataServer\Services\ServerConfigService;
use Illuminate\Config\Repository;

/*
 * Unit suite for ServerConfigService — the validation / clamping / shape /
 * immutable-key logic behind GET|POST /v1.1/config (docs/management-api-spec.md
 * §9).
 *
 * These tests run on the lightweight UnitTestCase (no container, no DB): the
 * override persistence is an in-memory double, and the file config is a plain
 * `Illuminate\Config\Repository`. The DB-backed round-trip + gate enforcement
 * is covered by tests/Feature/ServerConfig/ServerConfigTest.php.
 */

/**
 * In-memory {@see ServerConfigOverrideStore} double so the service logic can be
 * exercised without touching the `server_config_overrides` table.
 */
/**
 * @param array<string, mixed> $seed
 */
function staConfigStore(array $seed = []): ServerConfigOverrideStore
{
    return new class($seed) implements ServerConfigOverrideStore
    {
        /** @param array<string, mixed> $rows */
        public function __construct(private array $rows) {}

        public function all(): array
        {
            return $this->rows;
        }

        public function put(string $key, mixed $value): void
        {
            $this->rows[$key] = $value;
        }
    };
}

/**
 * Build the file-config repository mirroring `config/sensorthings.php`.
 */
function staConfigRepository(): Repository
{
    return new Repository([
        'sensorthings' => [
            'route_prefix' => 'v1.1',
            'connection' => 'pgsql_sta',
            'auth_middleware' => 'auth:sanctum',
            'middleware' => [],
            'gates' => ['read' => 'sta.read', 'write' => 'sta.write'],
            'pagination' => ['default_top' => 100, 'max_top' => 10_000],
            'odata' => ['expand_max_depth' => 2, 'expand_default_top' => 100],
            'bulk' => ['max_payload_bytes' => 1_048_576, 'max_items' => 1000],
            'links' => ['base_url' => null],
            'extensions_required' => ['timescaledb', 'postgis'],
            'conformance' => [
                'server_url' => 'http://localhost:8000/v1.1/',
                'oracle_url' => null,
            ],
        ],
        'database' => [
            'connections' => [
                'pgsql_sta' => ['driver' => 'pgsql'],
            ],
        ],
    ]);
}

/**
 * @param array<string, mixed> $overrides
 */
function staConfigService(array $overrides = []): ServerConfigService
{
    return new ServerConfigService(staConfigRepository(), staConfigStore($overrides));
}

it('mirrors the file defaults in the documented snake_case shape', function (): void {
    $body = staConfigService()->effective();

    expect($body['route_prefix'])->toBe('v1.1');
    expect($body['connection'])->toBe(['name' => 'pgsql_sta', 'driver' => 'pgsql']);
    expect($body['auth_middleware'])->toBe('auth:sanctum');
    expect($body['middleware'])->toBe([]);
    expect($body['gates'])->toBe(['read' => 'sta.read', 'write' => 'sta.write']);
    expect($body['pagination'])->toBe(['default_top' => 100, 'max_top' => 10_000]);
    expect($body['odata'])->toBe(['expand_max_depth' => 2, 'expand_default_top' => 100]);
    expect($body['bulk'])->toBe(['max_payload_bytes' => 1_048_576, 'max_items' => 1000]);
    expect($body['links'])->toBe(['base_url' => null]);
    expect($body['extensions_required'])->toBe(['timescaledb', 'postgis']);

    /** @var array<string, mixed> $conformance */
    $conformance = $body['conformance'];
    expect($conformance['server_url'])->toBe('http://localhost:8000/v1.1/');
    expect($conformance['oracle_url'])->toBeNull();
    expect($conformance['enabled_scenarios'])->toBe([]);
    expect($conformance['schedule'])->toBeNull();

    expect($body['tenancy'])->toBe(['schema_per_license' => false, 'default_schema' => 'public']);
    expect($body['retention'])->toBe(['observations_days' => null]);
});

it('exposes every key the portal serverConfig normaliser reads', function (): void {
    $body = staConfigService()->effective();

    foreach ([
        'route_prefix', 'connection', 'auth_middleware', 'middleware', 'gates',
        'pagination', 'odata', 'bulk', 'links', 'extensions_required',
        'conformance', 'tenancy', 'retention',
    ] as $key) {
        expect($body)->toHaveKey($key);
    }
});

it('layers persisted overrides on top of the file defaults', function (): void {
    $body = staConfigService([
        'pagination.max_top' => 500,
        'conformance.schedule' => '0 4 * * *',
        'conformance.enabled_scenarios' => ['Core / Sensing'],
    ])->effective();

    /** @var array<string, int> $pagination */
    $pagination = $body['pagination'];
    expect($pagination['max_top'])->toBe(500);
    expect($pagination['default_top'])->toBe(100);

    /** @var array<string, mixed> $conformance */
    $conformance = $body['conformance'];
    expect($conformance['schedule'])->toBe('0 4 * * *');
    expect($conformance['enabled_scenarios'])->toBe(['Core / Sensing']);
});

it('clamps an over-range pagination.max_top into bounds', function (): void {
    $body = staConfigService()->applyPatch(['pagination' => ['max_top' => 999_999_999]]);

    /** @var array<string, int> $pagination */
    $pagination = $body['pagination'];
    expect($pagination['max_top'])->toBe(100_000);
});

it('clamps an under-range value up to the minimum', function (): void {
    $body = staConfigService()->applyPatch(['odata' => ['expand_max_depth' => 0]]);

    /** @var array<string, int> $odata */
    $odata = $body['odata'];
    expect($odata['expand_max_depth'])->toBe(1);
});

it('clamps bulk limits at both ends', function (): void {
    $service = staConfigService();

    $low = $service->applyPatch(['bulk' => ['max_payload_bytes' => 1, 'max_items' => 0]]);
    /** @var array<string, int> $bulkLow */
    $bulkLow = $low['bulk'];
    expect($bulkLow['max_payload_bytes'])->toBe(1024);
    expect($bulkLow['max_items'])->toBe(1);

    $high = $service->applyPatch(['bulk' => ['max_payload_bytes' => 999_999_999, 'max_items' => 999_999]]);
    /** @var array<string, int> $bulkHigh */
    $bulkHigh = $high['bulk'];
    expect($bulkHigh['max_payload_bytes'])->toBe(33_554_432);
    expect($bulkHigh['max_items'])->toBe(10_000);
});

it('applies a patch and reflects it in the next effective read', function (): void {
    $service = staConfigService();
    $service->applyPatch(['pagination' => ['default_top' => 42]]);

    $body = $service->effective();
    /** @var array<string, int> $pagination */
    $pagination = $body['pagination'];
    expect($pagination['default_top'])->toBe(42);
});

it('accepts a numeric-string integer leaf', function (): void {
    $body = staConfigService()->applyPatch(['pagination' => ['max_top' => '250']]);

    /** @var array<string, int> $pagination */
    $pagination = $body['pagination'];
    expect($pagination['max_top'])->toBe(250);
});

it('de-duplicates and trims enabled_scenarios', function (): void {
    $body = staConfigService()->applyPatch([
        'conformance' => ['enabled_scenarios' => ['  Filter  ', 'Filter', '', 'Expand']],
    ]);

    /** @var array<string, mixed> $conformance */
    $conformance = $body['conformance'];
    expect($conformance['enabled_scenarios'])->toBe(['Filter', 'Expand']);
});

it('clears the schedule when an empty string is sent', function (): void {
    $service = staConfigService(['conformance.schedule' => '0 4 * * *']);
    $body = $service->applyPatch(['conformance' => ['schedule' => '']]);

    /** @var array<string, mixed> $conformance */
    $conformance = $body['conformance'];
    expect($conformance['schedule'])->toBeNull();
});

it('rejects an immutable top-level key', function (): void {
    expect(fn (): array => staConfigService()->applyPatch(['route_prefix' => 'v2.0']))
        ->toThrow(BadRequestException::class);
});

it('rejects the read-only connection block', function (): void {
    expect(fn (): array => staConfigService()->applyPatch(['connection' => ['name' => 'other']]))
        ->toThrow(BadRequestException::class);
});

it('rejects an unknown top-level key', function (): void {
    expect(fn (): array => staConfigService()->applyPatch(['mystery' => 1]))
        ->toThrow(BadRequestException::class);
});

it('rejects a read-only conformance leaf', function (): void {
    expect(fn (): array => staConfigService()->applyPatch([
        'conformance' => ['server_url' => 'http://evil.example/'],
    ]))->toThrow(BadRequestException::class);
});

it('rejects an unknown leaf inside an editable block', function (): void {
    expect(fn (): array => staConfigService()->applyPatch(['pagination' => ['bogus' => 1]]))
        ->toThrow(BadRequestException::class);
});

it('rejects a non-integer editable leaf', function (): void {
    expect(fn (): array => staConfigService()->applyPatch(['pagination' => ['max_top' => 'lots']]))
        ->toThrow(BadRequestException::class);
});

it('rejects a malformed cron schedule', function (): void {
    expect(fn (): array => staConfigService()->applyPatch(['conformance' => ['schedule' => 'not a cron']]))
        ->toThrow(BadRequestException::class);
});

it('accepts a valid 5-field cron schedule', function (): void {
    $body = staConfigService()->applyPatch(['conformance' => ['schedule' => '*/15 0-6 * * 1-5']]);

    /** @var array<string, mixed> $conformance */
    $conformance = $body['conformance'];
    expect($conformance['schedule'])->toBe('*/15 0-6 * * 1-5');
});

it('ignores an empty patch without persisting anything', function (): void {
    $body = staConfigService()->applyPatch([]);

    /** @var array<string, int> $pagination */
    $pagination = $body['pagination'];
    expect($pagination['default_top'])->toBe(100);
});
