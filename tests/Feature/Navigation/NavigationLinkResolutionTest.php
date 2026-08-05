<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\Configuration;
use Collaborall\TestbedSensordataServer\Entities\DeviceModel;
use Collaborall\TestbedSensordataServer\Entities\DeviceSecret;
use Collaborall\TestbedSensordataServer\Entities\Task;
use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Support\ObservationTypes;
use Collaborall\TestbedSensordataServer\Tests\Factories\DatastreamFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\FeatureOfInterestFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\LocationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservationFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\SensorFactory;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * Systematic navigation-link contract guard.
 *
 * OGC 15-078r6 § 9.2.4 — every `<Rel>@iot.navigationLink` a resource emits is
 * a URL the server itself hands to the client, so it MUST resolve. A missing
 * route surfaces as the 405 Method-Not-Allowed reported on the live server
 * (Geonovum testbed bug thread — Observations(id)/Datastream,
 * TaskingCapabilities(id)/Thing, ...).
 *
 * Rather than pin each path by hand (which is exactly how the gaps slipped in —
 * a link was advertised but no matching route test was written), this test
 * seeds a fully-linked core entity graph, walks EVERY advertised navigation
 * link on EVERY core entity, and asserts each one resolves. New entities /
 * navigation links are covered automatically the moment they are seeded here.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement(
        'TRUNCATE tasks, tasking_capabilities, device_secrets, configurations, device_models, observations, features_of_interest, datastreams, historical_location_locations, historical_locations, thing_locations, locations, things, sensors, observed_properties RESTART IDENTITY CASCADE'
    );

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/**
 * Seed one of every core entity, fully linked, so every advertised navigation
 * link on every entity has a live target to resolve to.
 */
function seedLinkedCoreGraph(): void
{
    $thing = ThingFactory::create(['name' => 'T', 'type' => 'device']);
    $location = LocationFactory::create(['name' => 'L']);
    // Linking a Location to a Thing fires the § 8.2.3 HistoricalLocation
    // trigger (ThingLocationPivotObserver), so a HistoricalLocation snapshot —
    // itself linked back to the Location — exists after this attach.
    $thing->locations()->attach($location->id);

    $sensor = SensorFactory::create(['name' => 'S']);
    $op = ObservedPropertyFactory::create(['name' => 'OP']);
    $datastream = DatastreamFactory::create([
        'name' => 'DS',
        'observation_type' => ObservationTypes::MEASUREMENT,
        'thing_id' => $thing->id,
        'sensor_id' => $sensor->id,
        'observed_property_id' => $op->id,
    ]);
    $foi = FeatureOfInterestFactory::create(['name' => 'FoI']);
    ObservationFactory::create([
        'datastream_id' => $datastream->id,
        'feature_of_interest_id' => $foi->id,
        'phenomenon_time' => '2026-05-19T10:00:00Z',
        'result' => json_encode(1.0),
    ]);
}

/**
 * Strip the configured base host so an advertised absolute navigationLink
 * (`http://localhost/v1.1/Observations(1)/Datastream`) can be re-requested
 * as a server-relative path via the test client.
 */
function toRequestPath(string $navigationLink): string
{
    $path = parse_url($navigationLink, PHP_URL_PATH);

    return is_string($path) ? $path : $navigationLink;
}

it('resolves every advertised navigation link across the core entity graph', function (): void {
    seedLinkedCoreGraph();

    $collections = [
        'Things', 'Locations', 'HistoricalLocations', 'Datastreams',
        'Sensors', 'ObservedProperties', 'Observations', 'FeaturesOfInterest',
    ];

    $checked = 0;

    foreach ($collections as $set) {
        $listResponse = $this->getJson('/v1.1/'.$set);
        $listResponse->assertOk();

        $items = sta($listResponse)->value();
        expect($items)->not->toBeEmpty("expected a seeded {$set} row to walk navigation links from");

        /** @var array<string, mixed> $entity */
        $entity = $items[0];

        foreach ($entity as $key => $value) {
            if (! is_string($key) || ! str_ends_with($key, '@iot.navigationLink') || ! is_string($value)) {
                continue;
            }

            $path = toRequestPath($value);
            $navResponse = $this->getJson($path);
            $status = $navResponse->status();

            // The link the server advertised must be routable. 405 is the
            // exact "advertised but unrouted" regression; 5xx would mean the
            // handler exists but blew up. Either is a contract break.
            expect($status)->not->toBe(405, "navigation link {$key} ({$path}) is advertised but not routed (405)");
            expect($status)->toBeLessThan(500, "navigation link {$key} ({$path}) advertised by {$set} failed with {$status}");
            expect($status)->toBe(200, "navigation link {$key} ({$path}) advertised by {$set} did not resolve to its linked target");

            $checked++;
        }
    }

    // Guard against the graph silently degrading to "no links walked" (e.g. a
    // resource stops emitting links) — that would make this test vacuously green.
    expect($checked)->toBeGreaterThanOrEqual(15);
})->group('integration');

/**
 * Seed the RQ3 device-registration graph (references/RQ3-SPEC.md §1.x), fully
 * linked, so every advertised RQ3 navigation link has a live target:
 *   - a connector Thing controlling a device Thing (ControlledDevices /
 *     ControllingConnector),
 *   - a DeviceModel + Configuration (Thing/DeviceModel links),
 *   - a DeviceSecret on the device Thing,
 *   - a TaskingCapability on the connector Thing + a Task under it.
 */
function seedLinkedRq3Graph(): void
{
    $connector = ThingFactory::create(['name' => 'Connector', 'type' => 'connector']);
    $device = ThingFactory::create([
        'name' => 'Device',
        'type' => 'device',
        'controlling_connector_id' => $connector->id,
    ]);

    $deviceModel = DeviceModel::query()->create([
        'name' => 'DM',
        'description' => 'device model',
        'config_schema' => [],
        'properties' => [],
    ]);

    Configuration::query()->create([
        'thing_id' => $device->id,
        'device_model_id' => $deviceModel->id,
        'status' => 'active',
        'payload' => [],
        'schema_snapshot' => [],
    ]);

    DeviceSecret::query()->create([
        'thing_id' => $device->id,
        'name' => 'broker-password',
        'type' => 'password',
        'value_encrypted' => 'BASE64CIPHERTEXT==',
        'pubkey_fingerprint' => 'SHA256:abcdef',
    ]);

    $capability = TaskingCapability::query()->create([
        'name' => 'TC',
        'description' => 'tasking capability',
        'thing_id' => $connector->id,
        'tasking_parameters' => [],
        'properties' => [],
    ]);

    Task::query()->create([
        'tasking_capability_id' => $capability->id,
        'tasking_parameters' => ['cmd' => 'noop'],
        'status' => 'created',
    ]);
}

it('resolves every advertised navigation link across the RQ3 device-registration graph', function (): void {
    seedLinkedRq3Graph();

    // RQ3 entity sets (references/RQ3-SPEC.md §1.x) advertised at the service
    // root — the RQ3 routes exist (routes/sta.php §RQ3), and this walk
    // enforces that every advertised RQ3 navigationLink actually resolves so
    // drift (a link added without a route) fails the guard.
    $collections = [
        'DeviceModels', 'Configurations', 'DeviceSecrets',
        'TaskingCapabilities', 'Tasks', 'Things',
    ];

    $checked = 0;

    foreach ($collections as $set) {
        $listResponse = $this->getJson('/v1.1/'.$set);
        $listResponse->assertOk();

        $items = sta($listResponse)->value();
        expect($items)->not->toBeEmpty("expected a seeded {$set} row to walk navigation links from");

        foreach ($items as $entity) {
            if (! is_array($entity)) {
                continue;
            }
            foreach ($entity as $key => $value) {
                if (! is_string($key) || ! str_ends_with($key, '@iot.navigationLink') || ! is_string($value)) {
                    continue;
                }

                $path = toRequestPath($value);
                $navResponse = $this->getJson($path);
                $status = $navResponse->status();

                expect($status)->not->toBe(405, "RQ3 navigation link {$key} ({$path}) is advertised but not routed (405)");
                expect($status)->toBeLessThan(500, "RQ3 navigation link {$key} ({$path}) advertised by {$set} failed with {$status}");
                expect($status)->toBe(200, "RQ3 navigation link {$key} ({$path}) advertised by {$set} did not resolve to its linked target");

                $checked++;
            }
        }
    }

    // The RQ3 graph advertises Thing→ControlledDevices/ControllingConnector/
    // Configurations/DeviceSecrets/TaskingCapabilities plus each RQ3 entity's
    // back-links, so a healthy walk touches well over a dozen links.
    expect($checked)->toBeGreaterThanOrEqual(12);
})->group('integration');

it('still resolves collection navigation links when the target set is empty', function (): void {
    // A bare Thing with no Datastreams/Locations must still hand out working
    // collection links — an empty collection is 200, never 405.
    $thing = ThingFactory::create(['name' => 'Bare', 'type' => 'device']);

    foreach (['Datastreams', 'HistoricalLocations', 'Locations'] as $rel) {
        $response = $this->getJson('/v1.1/Things('.$thing->id.')/'.$rel);
        $response->assertOk();
        expect(sta($response)->body())->toHaveKey('value');
    }
})->group('integration');
