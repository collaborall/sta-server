<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests;

use Collaborall\TestbedSensordataServer\Http\Middleware\EnsureExtensionsAvailable;
use Collaborall\TestbedSensordataServer\SensorThingsServiceProvider;
use Collaborall\TestbedSensordataServer\Support\AssertsExtensions;
use Illuminate\Foundation\Application;
use Illuminate\Testing\PendingCommand;
use Orchestra\Testbench\TestCase as Orchestra;
use Override;

abstract class TestCase extends Orchestra
{
    /**
     * Reset the per-process verification cache so each test exercises the
     * full middleware path. Tests that want the production guard re-bind it
     * explicitly; tests that don't need it inherit the no-op stub installed
     * by defineEnvironment() below.
     */
    protected function setUp(): void
    {
        parent::setUp();

        EnsureExtensionsAvailable::reset();
    }

    /**
     * Narrow the Laravel signature `PendingCommand|int` down to `PendingCommand`.
     * reason: the suite never calls `withoutMockingConsoleOutput()`, so the int
     * branch is unreachable. Static analysis at level max needs the narrow type
     * to chain `->run()` without a per-call ignore — STA-014.
     *
     * @param array<string, mixed> $parameters
     */
    #[Override]
    public function artisan($command, $parameters = []): PendingCommand
    {
        /** @var PendingCommand $pending */
        $pending = parent::artisan($command, $parameters);

        return $pending;
    }

    /**
     * @param Application $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            SensorThingsServiceProvider::class,
        ];
    }

    /**
     * Configure Testbench to use a Postgres connection backed by the docker
     * compose service. Tests that need real timescaledb/postgis behaviour
     * rely on this connection; pure-unit tests do not touch the DB at all.
     */
    protected function defineEnvironment($app): void
    {
        // reason: defineEnvironment() runs before the config cache is hydrated
        // for the test bench; env() here is the canonical Orchestra Testbench
        // pattern for injecting per-suite Postgres credentials. Larastan's
        // noEnvCallsOutsideOfConfig guard does not apply to test bootstrap.
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        $host = env('STA_DB_HOST', '127.0.0.1');
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        $port = (int) env('STA_DB_PORT', 54329);
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        $database = env('STA_DB_DATABASE', 'sensorthings');
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        $username = env('STA_DB_USERNAME', 'sta');
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        $password = env('STA_DB_PASSWORD', 'sta');
        // @phpstan-ignore larastan.noEnvCallsOutsideOfConfig
        $schema = env('STA_DB_SCHEMA', 'public');

        $app['config']->set('database.default', 'pgsql_sta');
        $app['config']->set('database.connections.pgsql_sta', [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => $port,
            'database' => $database,
            'username' => $username,
            'password' => $password,
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => $schema,
            'sslmode' => 'prefer',
        ]);

        $app['config']->set('sensorthings.connection', 'pgsql_sta');
        $app['config']->set('sensorthings.links.base_url', 'http://localhost/v1.1');

        // reason: most feature tests do not need a real Postgres connection.
        // Default the AssertsExtensions binding to a no-op so the route
        // group's EnsureExtensionsAvailable middleware does not query the
        // database during unrelated tests. Integration tests under the
        // 'integration' group request the real ExtensionGuard explicitly.
        $app->bind(AssertsExtensions::class, fn (): AssertsExtensions => new class implements AssertsExtensions
        {
            public function assert(): void
            {
                // no-op stub for non-integration tests
            }
        });
    }
}
