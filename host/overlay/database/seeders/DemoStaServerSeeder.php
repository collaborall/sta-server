<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;
use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Illuminate\Database\Seeder;
use stdClass;

/**
 * Demo seed for the Brabantse Delta pump scenario.
 *
 * Idempotent: re-runs safely. Looks up by name; only creates missing rows.
 *
 * Output: prints a fresh Sanctum PAT for the `sta-connector1` user on
 * every run. Older tokens are revoked so we don't leave a trail.
 */
final class DemoStaServerSeeder extends Seeder
{
    public function run(): void
    {
        $this->seedEntities();
        $this->emitConnectorToken('sta-connector1');
        $this->emitConnectorToken('sta-portal-demo');
    }

    private function seedEntities(): void
    {
        $thing = Thing::firstOrCreate(
            ['name' => 'Pomp RWZI Bath'],
            [
                'description' => 'Demo asset — pomp in RWZI Bath (Brabantse Delta testbed).',
                'properties' => ['site' => 'rwzi-bath', 'asset_tag' => 'pomp-1'],
            ],
        );

        $location = Location::firstOrCreate(
            ['name' => 'RWZI Bath'],
            [
                'description' => 'Rioolwaterzuiveringsinstallatie Bath.',
                'encoding_type' => 'application/geo+json',
                'location' => [
                    'type' => 'Point',
                    'coordinates' => [4.222, 51.402],
                ],
                'properties' => new stdClass,
            ],
        );

        // ThingLocationPivot (many-to-many) — only attach if missing.
        $thing->locations()->syncWithoutDetaching([$location->id]);

        $sensorDruk = Sensor::firstOrCreate(
            ['name' => 'Drukopnemer pomp-1'],
            [
                'description' => 'Pressure sensor on the discharge side.',
                'encoding_type' => 'application/pdf',
                'metadata' => 'https://example.org/datasheets/drukopnemer.pdf',
                'properties' => new stdClass,
            ],
        );

        $sensorDebiet = Sensor::firstOrCreate(
            ['name' => 'Debietmeter pomp-1'],
            [
                'description' => 'Flow meter on the discharge side.',
                'encoding_type' => 'application/pdf',
                'metadata' => 'https://example.org/datasheets/debietmeter.pdf',
                'properties' => new stdClass,
            ],
        );

        $opDruk = ObservedProperty::firstOrCreate(
            ['name' => 'Druk'],
            [
                'definition' => 'http://qudt.org/vocab/quantitykind/Pressure',
                'description' => 'Gauge pressure at the pump discharge.',
                'properties' => new stdClass,
            ],
        );

        $opDebiet = ObservedProperty::firstOrCreate(
            ['name' => 'Debiet'],
            [
                'definition' => 'http://qudt.org/vocab/quantitykind/VolumeFlowRate',
                'description' => 'Volume flow rate at the pump discharge.',
                'properties' => new stdClass,
            ],
        );

        Datastream::firstOrCreate(
            [
                'name' => 'Pomp-1 druk',
                'thing_id' => $thing->id,
                'sensor_id' => $sensorDruk->id,
                'observed_property_id' => $opDruk->id,
            ],
            [
                'description' => 'Druk-tijdreeks van pomp-1.',
                'unit_of_measurement' => [
                    'name' => 'Kilopascal',
                    'symbol' => 'kPa',
                    'definition' => 'http://qudt.org/vocab/unit/KiloPA',
                ],
                'observation_type' => 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
                'properties' => new stdClass,
            ],
        );

        Datastream::firstOrCreate(
            [
                'name' => 'Pomp-1 debiet',
                'thing_id' => $thing->id,
                'sensor_id' => $sensorDebiet->id,
                'observed_property_id' => $opDebiet->id,
            ],
            [
                'description' => 'Debiet-tijdreeks van pomp-1.',
                'unit_of_measurement' => [
                    'name' => 'Cubic metres per hour',
                    'symbol' => 'm³/h',
                    'definition' => 'http://qudt.org/vocab/unit/M3-PER-HR',
                ],
                'observation_type' => 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
                'properties' => new stdClass,
            ],
        );

        // ---- Pump #2 -- mirrors pump #1 layout but on its own Thing so the
        // portal demo can show multiple assets side by side and the connector
        // routes each fake sensor to a distinct Datastream.
        $thing2 = Thing::firstOrCreate(
            ['name' => 'Pomp RWZI Bath #2'],
            [
                'description' => 'Demo asset — tweede pomp in RWZI Bath. Hogere baseline, andere amplitude — voor side-by-side vergelijking in de portal.',
                'properties' => ['site' => 'rwzi-bath', 'asset_tag' => 'pomp-2'],
            ],
        );
        $thing2->locations()->syncWithoutDetaching([$location->id]);

        $sensorDruk2 = Sensor::firstOrCreate(
            ['name' => 'Drukopnemer pomp-2'],
            [
                'description' => 'Pressure sensor on the discharge side of pump #2.',
                'encoding_type' => 'application/pdf',
                'metadata' => 'https://example.org/datasheets/drukopnemer.pdf',
                'properties' => new stdClass,
            ],
        );

        $sensorDebiet2 = Sensor::firstOrCreate(
            ['name' => 'Debietmeter pomp-2'],
            [
                'description' => 'Flow meter on the discharge side of pump #2.',
                'encoding_type' => 'application/pdf',
                'metadata' => 'https://example.org/datasheets/debietmeter.pdf',
                'properties' => new stdClass,
            ],
        );

        Datastream::firstOrCreate(
            [
                'name' => 'Pomp-2 druk',
                'thing_id' => $thing2->id,
                'sensor_id' => $sensorDruk2->id,
                'observed_property_id' => $opDruk->id,
            ],
            [
                'description' => 'Druk-tijdreeks van pomp-2.',
                'unit_of_measurement' => [
                    'name' => 'Kilopascal',
                    'symbol' => 'kPa',
                    'definition' => 'http://qudt.org/vocab/unit/KiloPA',
                ],
                'observation_type' => 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
                'properties' => new stdClass,
            ],
        );

        Datastream::firstOrCreate(
            [
                'name' => 'Pomp-2 debiet',
                'thing_id' => $thing2->id,
                'sensor_id' => $sensorDebiet2->id,
                'observed_property_id' => $opDebiet->id,
            ],
            [
                'description' => 'Debiet-tijdreeks van pomp-2.',
                'unit_of_measurement' => [
                    'name' => 'Cubic metres per hour',
                    'symbol' => 'm³/h',
                    'definition' => 'http://qudt.org/vocab/unit/M3-PER-HR',
                ],
                'observation_type' => 'http://www.opengis.net/def/observationType/OGC-OM/2.0/OM_Measurement',
                'properties' => new stdClass,
            ],
        );

        $this->command->info('STA entities ready: 2 Things, 1 Location, 4 Sensors, 2 ObservedProperties, 4 Datastreams.');
    }

    private function emitConnectorToken(string $userName): void
    {
        $user = User::firstOrCreate(
            ['email' => $userName.'@sta.example.org'],
            [
                'name' => $userName,
                'password' => bcrypt(bin2hex(random_bytes(16))),
            ],
        );

        // Revoke the previous token of the same name so the printed token
        // is always the only valid one.
        $user->tokens()->where('name', $userName)->delete();

        $token = $user->createToken($userName)->plainTextToken;

        $this->command->info("--- Sanctum PAT for {$userName} ---");
        $this->command->line($token);
        $this->command->info('--- end ---');
    }
}
