<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Navigation;

use Collaborall\TestbedSensordataServer\Entities\Configuration;
use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Collaborall\TestbedSensordataServer\Entities\DeviceModel;
use Collaborall\TestbedSensordataServer\Entities\DeviceSecret;
use Collaborall\TestbedSensordataServer\Entities\FeatureOfInterest;
use Collaborall\TestbedSensordataServer\Entities\HistoricalLocation;
use Collaborall\TestbedSensordataServer\Entities\Location;
use Collaborall\TestbedSensordataServer\Entities\Observation;
use Collaborall\TestbedSensordataServer\Entities\ObservedProperty;
use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Collaborall\TestbedSensordataServer\Entities\Task;
use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Http\Resources\ConfigurationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\DatastreamResource;
use Collaborall\TestbedSensordataServer\Http\Resources\DeviceModelResource;
use Collaborall\TestbedSensordataServer\Http\Resources\DeviceSecretResource;
use Collaborall\TestbedSensordataServer\Http\Resources\FeatureOfInterestResource;
use Collaborall\TestbedSensordataServer\Http\Resources\HistoricalLocationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\LocationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservationResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ObservedPropertyResource;
use Collaborall\TestbedSensordataServer\Http\Resources\SensorResource;
use Collaborall\TestbedSensordataServer\Http\Resources\TaskingCapabilityResource;
use Collaborall\TestbedSensordataServer\Http\Resources\TaskResource;
use Collaborall\TestbedSensordataServer\Http\Resources\ThingResource;
use Collaborall\TestbedSensordataServer\Services\ODataParser\OdataFilterableEntity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The single source of truth for OGC SensorThings navigation topology, backing
 * the arbitrary-depth resource-path resolver (OGC 15-078r6 § 9.2.4/§9.3.2 —
 * e.g. `Observations(1)/Datastream/Thing/Locations`).
 *
 * The single-hop routes each `Route::staNavigation()` registers cover depth-1
 * traversal; this map lets {@see ResourcePathController}
 * walk the same relationships to any depth without a combinatorial explosion of
 * explicit routes.
 *
 * The navigation names below are exactly the `<Rel>@iot.navigationLink` names
 * the entity resources advertise; the Eloquent relation method backing each is
 * `lcfirst(<Rel>)` across every entity, and the cardinality (to-one vs to-many)
 * is read from the live relation instance at walk time — so this map only needs
 * to whitelist the legal (set → navigation → target set) edges.
 */
final class NavigationMap
{
    /**
     * Entity set name → Eloquent model class. Every entity is both a Model and
     * an OdataFilterableEntity, so callers can drive `::query()` and the OData
     * pipeline off the resolved class without re-narrowing.
     *
     * @var array<string, class-string<Model&OdataFilterableEntity>>
     */
    private const array ENTITY_CLASS = [
        'Things' => Thing::class,
        'Locations' => Location::class,
        'HistoricalLocations' => HistoricalLocation::class,
        'Datastreams' => Datastream::class,
        'Sensors' => Sensor::class,
        'ObservedProperties' => ObservedProperty::class,
        'Observations' => Observation::class,
        'FeaturesOfInterest' => FeatureOfInterest::class,
        'DeviceModels' => DeviceModel::class,
        'Configurations' => Configuration::class,
        'DeviceSecrets' => DeviceSecret::class,
        'TaskingCapabilities' => TaskingCapability::class,
        'Tasks' => Task::class,
    ];

    /**
     * Entity set name → JsonResource class used to render one entity.
     *
     * @var array<string, class-string<JsonResource>>
     */
    private const array RESOURCE_CLASS = [
        'Things' => ThingResource::class,
        'Locations' => LocationResource::class,
        'HistoricalLocations' => HistoricalLocationResource::class,
        'Datastreams' => DatastreamResource::class,
        'Sensors' => SensorResource::class,
        'ObservedProperties' => ObservedPropertyResource::class,
        'Observations' => ObservationResource::class,
        'FeaturesOfInterest' => FeatureOfInterestResource::class,
        'DeviceModels' => DeviceModelResource::class,
        'Configurations' => ConfigurationResource::class,
        'DeviceSecrets' => DeviceSecretResource::class,
        'TaskingCapabilities' => TaskingCapabilityResource::class,
        'Tasks' => TaskResource::class,
    ];

    /**
     * Entity set → (navigation property name → target entity set). This is the
     * whitelist of legal navigation edges; it mirrors exactly the navigation
     * links the resources advertise, so a client can only walk relationships
     * the server itself exposes.
     *
     * @var array<string, array<string, string>>
     */
    private const array NAVIGATIONS = [
        'Things' => [
            'Locations' => 'Locations',
            'HistoricalLocations' => 'HistoricalLocations',
            'Datastreams' => 'Datastreams',
            'Configurations' => 'Configurations',
            'DeviceSecrets' => 'DeviceSecrets',
            'TaskingCapabilities' => 'TaskingCapabilities',
            'ControlledDevices' => 'Things',
            'ControllingConnector' => 'Things',
        ],
        'Locations' => [
            'Things' => 'Things',
            'HistoricalLocations' => 'HistoricalLocations',
        ],
        'HistoricalLocations' => [
            'Thing' => 'Things',
            'Locations' => 'Locations',
        ],
        'Datastreams' => [
            'Observations' => 'Observations',
            'ObservedProperty' => 'ObservedProperties',
            'Sensor' => 'Sensors',
            'Thing' => 'Things',
        ],
        'Sensors' => [
            'Datastreams' => 'Datastreams',
        ],
        'ObservedProperties' => [
            'Datastreams' => 'Datastreams',
        ],
        'Observations' => [
            'Datastream' => 'Datastreams',
            'FeatureOfInterest' => 'FeaturesOfInterest',
        ],
        'FeaturesOfInterest' => [
            'Observations' => 'Observations',
        ],
        'DeviceModels' => [
            'Sensors' => 'Sensors',
            'Configurations' => 'Configurations',
            'CompatibleConnectorModels' => 'DeviceModels',
        ],
        'Configurations' => [
            'DeviceModel' => 'DeviceModels',
            'Thing' => 'Things',
        ],
        'DeviceSecrets' => [
            'Thing' => 'Things',
        ],
        'TaskingCapabilities' => [
            'Thing' => 'Things',
            'Tasks' => 'Tasks',
        ],
        'Tasks' => [
            'TaskingCapability' => 'TaskingCapabilities',
        ],
    ];

    public static function isEntitySet(string $set): bool
    {
        return array_key_exists($set, self::ENTITY_CLASS);
    }

    /**
     * @return class-string<Model&OdataFilterableEntity>|null
     */
    public static function entityClass(string $set): ?string
    {
        return self::ENTITY_CLASS[$set] ?? null;
    }

    /**
     * @return class-string<JsonResource>|null
     */
    public static function resourceClass(string $set): ?string
    {
        return self::RESOURCE_CLASS[$set] ?? null;
    }

    /**
     * The target entity set reachable from `$fromSet` via navigation property
     * `$navigation`, or null when the edge is not a legal navigation.
     */
    public static function targetSet(string $fromSet, string $navigation): ?string
    {
        return self::NAVIGATIONS[$fromSet][$navigation] ?? null;
    }

    /**
     * The Eloquent relation method backing a navigation property. The mapping
     * is `lcfirst()` across every entity in the model (e.g. `Datastream` →
     * `datastream`, `HistoricalLocations` → `historicalLocations`).
     */
    public static function relationMethod(string $navigation): string
    {
        return lcfirst($navigation);
    }
}
