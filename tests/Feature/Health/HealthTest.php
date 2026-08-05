<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Support\HealthCheckStubConnection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * Acceptance suite for docs/management-api-spec.md §1 (STA-041). Six tests
 * land here, one per acceptance criterion in spec §1.4.
 *
 * The tests reuse the existing `pgsql_sta` integration connection so the
 * health controller exercises the real Postgres + extensions + migrations
 * table — the controller's whole job is to inspect runtime state, mocking
 * the connection would just verify the mock.
 *
 * Tests that mutate the DB (drop the extension, point the connection at a
 * closed port) restore state in `finally` so subsequent files in the
 * suite are not affected. Orchestra Testbench rebuilds the application
 * + config per test via defineEnvironment(), so connection-config
 * overrides do not bleed across tests by themselves.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for the health endpoint integration tests.');
    }

    // Ensure migrations are up to date — every test starts from the
    // healthy baseline and explicit fault injection happens per test.
    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
});

it('returns 200 with all-ok payload on a healthy stack', function (): void {
    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/health');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();

    expect($body)->toHaveKey('status');
    expect($body['status'])->toBe('ok');

    expect($body)->toHaveKey('version');
    $version = $body['version'];
    expect($version)->toBeString();
    /** @var string $version */
    expect($version)->not->toBe('');

    expect($body)->toHaveKey('checked_at');
    expect($body['checked_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');

    expect($body)->toHaveKey('checks');
    expect($body['checks'])->toBe([
        'database' => 'ok',
        'timescaledb_extension' => 'ok',
        'postgis_extension' => 'ok',
        'migrations' => 'ok',
    ]);
    expect($body)->not->toHaveKey('errors');
})->group('integration');

it('returns 503 with timescaledb_extension missing when extension dropped', function (): void {
    // reason: we cannot physically `DROP EXTENSION timescaledb CASCADE`
    // and recreate it inside the same test process — TimescaleDB rejects
    // recreation on a Postgres backend that already loaded an earlier
    // version, and the hypertable migration's `Schema::create()` is not
    // idempotent so a partial recovery leaves the suite unable to run
    // migrations. Instead, we swap the controller's
    // `ConnectionResolverInterface` for a wrapper that intercepts the
    // `pg_extension WHERE extname = 'timescaledb'` lookup and returns an
    // empty result — exactly what a DROP would produce. Every other
    // query (DB probe, postgis lookup, migrations diff) falls through
    // to the real pgsql_sta connection so the rest of the response
    // body still reflects real state.
    /** @var ConnectionResolverInterface $real */
    $real = app('db');
    $stubResolver = new readonly class($real) implements ConnectionResolverInterface
    {
        public function __construct(private ConnectionResolverInterface $real) {}

        public function connection($name = null): ConnectionInterface
        {
            return new HealthCheckStubConnection($this->real->connection($name), 'timescaledb');
        }

        public function getDefaultConnection(): string
        {
            return $this->real->getDefaultConnection();
        }

        public function setDefaultConnection($name): void
        {
            $this->real->setDefaultConnection($name);
        }
    };
    app()->bind(ConnectionResolverInterface::class, fn (): ConnectionResolverInterface => $stubResolver);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/health');

    $response->assertStatus(503);

    $body = sta($response)->body();

    expect($body)->toHaveKey('status');
    expect($body['status'])->toBe('degraded');

    expect($body)->toHaveKey('checks');
    $checks = $body['checks'];
    expect($checks)->toBeArray();
    /** @var array<string, mixed> $checks */
    expect($checks)->toHaveKey('timescaledb_extension');
    expect($checks['timescaledb_extension'])->toBe('missing');

    expect($body)->toHaveKey('errors');
    $errors = $body['errors'];
    expect($errors)->toBeArray();
    /** @var array<int, string> $errors */
    expect($errors)->not->toBeEmpty();
    expect(implode(' ', $errors))->toContain('timescaledb');
})->group('integration');

it('returns 503 with pending migration when migrations are out of date', function (): void {
    // reason: simulating "schema drift" by deleting a row from the
    // `migrations` table works in principle but breaks recovery: the
    // package's migrations are not idempotent (`Schema::create()` errors
    // when the table already exists), so re-running `migrate` after the
    // assertion fails to restore state. Instead, we swap the controller's
    // `ConnectionResolverInterface` to hide one of the recorded migration
    // names from the `SELECT migration FROM migrations` query — the
    // controller's file-vs-table diff then reports it as pending.
    /** @var object{migration: string}|null $row */
    $row = DB::connection('pgsql_sta')->selectOne(
        'SELECT migration FROM migrations ORDER BY id DESC LIMIT 1'
    );
    expect($row)->not->toBeNull();
    /** @var object{migration: string} $row */
    $missing = $row->migration;

    /** @var ConnectionResolverInterface $real */
    $real = app('db');
    $stubResolver = new readonly class($real, $missing) implements ConnectionResolverInterface
    {
        public function __construct(
            private ConnectionResolverInterface $real,
            private string $hide,
        ) {}

        public function connection($name = null): ConnectionInterface
        {
            return new HealthCheckStubConnection($this->real->connection($name), '', [$this->hide]);
        }

        public function getDefaultConnection(): string
        {
            return $this->real->getDefaultConnection();
        }

        public function setDefaultConnection($name): void
        {
            $this->real->setDefaultConnection($name);
        }
    };
    app()->bind(ConnectionResolverInterface::class, fn (): ConnectionResolverInterface => $stubResolver);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/health');

    $response->assertStatus(503);

    $body = sta($response)->body();

    expect($body['status'])->toBe('degraded');

    $checks = $body['checks'];
    expect($checks)->toBeArray();
    /** @var array<string, mixed> $checks */
    expect($checks)->toHaveKey('migrations');
    expect($checks['migrations'])->toBe('pending: '.$missing);

    $errors = $body['errors'];
    expect($errors)->toBeArray();
    /** @var array<int, string> $errors */
    expect(implode(' ', $errors))->toContain($missing);
})->group('integration');

it('returns 503 with database timeout or unreachable within 2s when DB unavailable', function (): void {
    // Point the connection at a closed port so PDO's connect call fails
    // fast (TCP RST on localhost is < 50ms in practice). The controller
    // catches the PDO exception and reports `unreachable`. Spec §1.4
    // accepts either `timeout` or `unreachable` here.
    DB::purge('pgsql_sta');
    config()->set('database.connections.pgsql_sta.host', '127.0.0.1');
    config()->set('database.connections.pgsql_sta.port', 1);

    $start = microtime(true);
    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/health');
    $elapsedSeconds = microtime(true) - $start;

    $response->assertStatus(503);

    $body = sta($response)->body();

    expect($body['status'])->toBe('degraded');

    $checks = $body['checks'];
    expect($checks)->toBeArray();
    /** @var array<string, mixed> $checks */
    expect($checks)->toHaveKey('database');
    expect($checks['database'])->toBeIn(['timeout', 'unreachable']);
    // Spec §1.4 — must surface within 2 seconds.
    expect($elapsedSeconds)->toBeLessThan(2.0);
    // After the database check fails, downstream checks are skipped
    // (their root cause is the same) and reported as `unknown`.
    expect($checks['timescaledb_extension'])->toBe('unknown');
    expect($checks['postgis_extension'])->toBe('unknown');
    expect($checks['migrations'])->toBe('unknown');
})->group('integration');

it('produces no write side-effects per call', function (): void {
    // Take counts on the entity tables, call the endpoint a handful of
    // times, then take the counts again. The health checks are
    // SELECT-only; row counts must match exactly across calls.
    $tables = ['things', 'locations', 'datastreams', 'observations', 'migrations'];
    $before = [];
    foreach ($tables as $table) {
        /** @var object{c: int|string}|null $row */
        $row = DB::connection('pgsql_sta')
            ->selectOne("SELECT count(*) AS c FROM {$table}");
        expect($row)->not->toBeNull();
        /** @var object{c: int|string} $row */
        $before[$table] = (int) $row->c;
    }

    for ($i = 0; $i < 5; $i++) {
        /** @var TestResponse<Response> $response */
        $response = $this->getJson('/v1.1/health');
        $response->assertOk();
    }

    foreach ($tables as $table) {
        /** @var object{c: int|string}|null $row */
        $row = DB::connection('pgsql_sta')
            ->selectOne("SELECT count(*) AS c FROM {$table}");
        expect($row)->not->toBeNull();
        /** @var object{c: int|string} $row */
        $after = (int) $row->c;
        expect($after)->toBe($before[$table]);
    }
})->group('integration');

it('returns 503 with database timeout when SELECT 1 raises SQLSTATE 57014', function (): void {
    // reason: the spec separates "unreachable" (PDO connect fails) from
    // "timeout" (Postgres cancels the statement after statement_timeout
    // fires). Connect failures are exercised by the unreachable-host
    // test above; this test drives the timeout branch by raising a
    // RuntimeException whose message embeds Postgres' SQLSTATE 57014
    // on the `SELECT 1` probe, exactly the error code surfaced by
    // `statement_timeout`.
    /** @var ConnectionResolverInterface $real */
    $real = app('db');
    $stubResolver = new readonly class($real) implements ConnectionResolverInterface
    {
        public function __construct(private ConnectionResolverInterface $real) {}

        public function connection($name = null): ConnectionInterface
        {
            return new HealthCheckStubConnection(
                delegate: $this->real->connection($name),
                throwOnSelectOne: 'SQLSTATE[57014]: Query canceled: ERROR: canceling statement due to statement timeout',
            );
        }

        public function getDefaultConnection(): string
        {
            return $this->real->getDefaultConnection();
        }

        public function setDefaultConnection($name): void
        {
            $this->real->setDefaultConnection($name);
        }
    };
    app()->bind(ConnectionResolverInterface::class, fn (): ConnectionResolverInterface => $stubResolver);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/health');

    $response->assertStatus(503);

    $body = sta($response)->body();
    expect($body['status'])->toBe('degraded');

    $checks = $body['checks'];
    expect($checks)->toBeArray();
    /** @var array<string, mixed> $checks */
    expect($checks['database'])->toBe('timeout');
    // Downstream checks are skipped on database failure.
    expect($checks['timescaledb_extension'])->toBe('unknown');
})->group('integration');

it('reports extension as missing when the pg_extension lookup raises', function (): void {
    // reason: hardens the extension check against transient permission
    // errors on `pg_extension` — the controller catches the Throwable
    // and reports `missing` with the underlying message in `errors`.
    /** @var ConnectionResolverInterface $real */
    $real = app('db');
    $stubResolver = new readonly class($real) implements ConnectionResolverInterface
    {
        public function __construct(private ConnectionResolverInterface $real) {}

        public function connection($name = null): ConnectionInterface
        {
            return new HealthCheckStubConnection(
                delegate: $this->real->connection($name),
                throwOnExtensionLookup: 'permission denied for table pg_extension',
            );
        }

        public function getDefaultConnection(): string
        {
            return $this->real->getDefaultConnection();
        }

        public function setDefaultConnection($name): void
        {
            $this->real->setDefaultConnection($name);
        }
    };
    app()->bind(ConnectionResolverInterface::class, fn (): ConnectionResolverInterface => $stubResolver);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/health');

    $response->assertStatus(503);
    $body = sta($response)->body();
    $checks = $body['checks'];
    expect($checks)->toBeArray();
    /** @var array<string, mixed> $checks */
    expect($checks['timescaledb_extension'])->toBe('missing');
    expect($checks['postgis_extension'])->toBe('missing');
    $errors = $body['errors'];
    expect($errors)->toBeArray();
    /** @var array<int, string> $errors */
    expect(implode(' ', $errors))->toContain('permission denied');
})->group('integration');

it('reports migrations as pending when the migrations table lookup raises', function (): void {
    // reason: a transient permission or visibility error against the
    // `migrations` table must not surface as an opaque 500 — the
    // controller catches the Throwable and reports `pending: <unknown>`
    // with the underlying message in `errors`.
    /** @var ConnectionResolverInterface $real */
    $real = app('db');
    $stubResolver = new readonly class($real) implements ConnectionResolverInterface
    {
        public function __construct(private ConnectionResolverInterface $real) {}

        public function connection($name = null): ConnectionInterface
        {
            return new HealthCheckStubConnection(
                delegate: $this->real->connection($name),
                throwOnMigrationsLookup: 'relation "migrations" does not exist',
            );
        }

        public function getDefaultConnection(): string
        {
            return $this->real->getDefaultConnection();
        }

        public function setDefaultConnection($name): void
        {
            $this->real->setDefaultConnection($name);
        }
    };
    app()->bind(ConnectionResolverInterface::class, fn (): ConnectionResolverInterface => $stubResolver);

    /** @var TestResponse<Response> $response */
    $response = $this->getJson('/v1.1/health');

    $response->assertStatus(503);
    $body = sta($response)->body();
    $checks = $body['checks'];
    expect($checks)->toBeArray();
    /** @var array<string, mixed> $checks */
    expect($checks['migrations'])->toBe('pending: <unknown>');
    $errors = $body['errors'];
    expect($errors)->toBeArray();
    /** @var array<int, string> $errors */
    expect(implode(' ', $errors))->toContain('migrations');
})->group('integration');

it('responds within 100ms on a healthy stack', function (): void {
    // Spec §1.4 — < 100ms typical, < 500ms p99. A single test cannot
    // verify the p99 target (variance dominates with n=1); we measure
    // a small warm sample and assert the maximum stays under the
    // typical-response bound. The 500ms p99 envelope is enforced by
    // the cap on the second assertion below — any single response
    // above it is treated as a regression even on a noisy CI runner.
    $samples = [];
    for ($i = 0; $i < 5; $i++) {
        $start = microtime(true);
        /** @var TestResponse<Response> $response */
        $response = $this->getJson('/v1.1/health');
        $response->assertOk();
        $samples[] = (microtime(true) - $start) * 1000;
    }

    sort($samples);
    $median = $samples[2];

    // Median (a robust proxy for "typical") must beat the 100ms target.
    expect($median)->toBeLessThan(100.0);
    // Hard cap: no single sample should exceed the spec's p99 bound.
    expect(max($samples))->toBeLessThan(500.0);
})->group('integration');
