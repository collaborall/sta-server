<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

/*
 * Locks the route-name contract documented in ADR-0005:
 * `sensorthings.{Set}.{action}` — single `sensorthings.` prefix, supplied
 * by the route group in SensorThingsServiceProvider, not by the macro.
 *
 * STA-003+ will mirror Route::staResource for additional entity sets;
 * this test fails fast if the group prefix and the macro prefix collide
 * again.
 */

it('registers Things routes under the single sensorthings.{Set}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Things.index'))->toBeTrue();
    expect(Route::has('sensorthings.Things.show'))->toBeTrue();
    expect(Route::has('sensorthings.Things.store'))->toBeTrue();
    expect(Route::has('sensorthings.Things.update'))->toBeTrue();
    expect(Route::has('sensorthings.Things.replace'))->toBeTrue();
    expect(Route::has('sensorthings.Things.destroy'))->toBeTrue();
});

it('does not register double-prefixed sensorthings.sensorthings.* names', function (): void {
    expect(Route::has('sensorthings.sensorthings.Things.index'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Things.show'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Things.store'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Things.update'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Things.replace'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Things.destroy'))->toBeFalse();
});

it('registers the service-root capabilities route under sensorthings.capabilities', function (): void {
    expect(Route::has('sensorthings.capabilities'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.capabilities'))->toBeFalse();
});

it('registers Locations routes under the single sensorthings.{Set}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Locations.index'))->toBeTrue();
    expect(Route::has('sensorthings.Locations.show'))->toBeTrue();
    expect(Route::has('sensorthings.Locations.store'))->toBeTrue();
    expect(Route::has('sensorthings.Locations.update'))->toBeTrue();
    expect(Route::has('sensorthings.Locations.replace'))->toBeTrue();
    expect(Route::has('sensorthings.Locations.destroy'))->toBeTrue();
});

it('does not register double-prefixed Locations names', function (): void {
    expect(Route::has('sensorthings.sensorthings.Locations.index'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Locations.show'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Locations.store'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Locations.update'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Locations.replace'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Locations.destroy'))->toBeFalse();
});

it('registers the nested Things.Locations.index route under the sensorthings.{From}.{To}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Things.Locations.index'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.Things.Locations.index'))->toBeFalse();
});

it('registers Sensors routes under the single sensorthings.{Set}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Sensors.index'))->toBeTrue();
    expect(Route::has('sensorthings.Sensors.show'))->toBeTrue();
    expect(Route::has('sensorthings.Sensors.store'))->toBeTrue();
    expect(Route::has('sensorthings.Sensors.update'))->toBeTrue();
    expect(Route::has('sensorthings.Sensors.replace'))->toBeTrue();
    expect(Route::has('sensorthings.Sensors.destroy'))->toBeTrue();
});

it('does not register double-prefixed Sensors names', function (): void {
    expect(Route::has('sensorthings.sensorthings.Sensors.index'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Sensors.show'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Sensors.store'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Sensors.update'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Sensors.replace'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Sensors.destroy'))->toBeFalse();
});

it('registers ObservedProperties routes under the single sensorthings.{Set}.{action} contract', function (): void {
    expect(Route::has('sensorthings.ObservedProperties.index'))->toBeTrue();
    expect(Route::has('sensorthings.ObservedProperties.show'))->toBeTrue();
    expect(Route::has('sensorthings.ObservedProperties.store'))->toBeTrue();
    expect(Route::has('sensorthings.ObservedProperties.update'))->toBeTrue();
    expect(Route::has('sensorthings.ObservedProperties.replace'))->toBeTrue();
    expect(Route::has('sensorthings.ObservedProperties.destroy'))->toBeTrue();
});

it('does not register double-prefixed ObservedProperties names', function (): void {
    expect(Route::has('sensorthings.sensorthings.ObservedProperties.index'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.ObservedProperties.show'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.ObservedProperties.store'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.ObservedProperties.update'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.ObservedProperties.replace'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.ObservedProperties.destroy'))->toBeFalse();
});

it('registers HistoricalLocations routes under the single sensorthings.{Set}.{action} contract', function (): void {
    expect(Route::has('sensorthings.HistoricalLocations.index'))->toBeTrue();
    expect(Route::has('sensorthings.HistoricalLocations.show'))->toBeTrue();
    expect(Route::has('sensorthings.HistoricalLocations.store'))->toBeTrue();
    expect(Route::has('sensorthings.HistoricalLocations.update'))->toBeTrue();
    expect(Route::has('sensorthings.HistoricalLocations.replace'))->toBeTrue();
    expect(Route::has('sensorthings.HistoricalLocations.destroy'))->toBeTrue();
});

it('does not register double-prefixed HistoricalLocations names', function (): void {
    expect(Route::has('sensorthings.sensorthings.HistoricalLocations.index'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.HistoricalLocations.show'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.HistoricalLocations.store'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.HistoricalLocations.update'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.HistoricalLocations.replace'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.HistoricalLocations.destroy'))->toBeFalse();
});

it('registers the nested Things.HistoricalLocations.index route under the sensorthings.{From}.{To}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Things.HistoricalLocations.index'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.Things.HistoricalLocations.index'))->toBeFalse();
});

it('registers the nested Locations.HistoricalLocations.index route under the sensorthings.{From}.{To}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Locations.HistoricalLocations.index'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.Locations.HistoricalLocations.index'))->toBeFalse();
});

it('registers Datastreams routes under the single sensorthings.{Set}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Datastreams.index'))->toBeTrue();
    expect(Route::has('sensorthings.Datastreams.show'))->toBeTrue();
    expect(Route::has('sensorthings.Datastreams.store'))->toBeTrue();
    expect(Route::has('sensorthings.Datastreams.update'))->toBeTrue();
    expect(Route::has('sensorthings.Datastreams.replace'))->toBeTrue();
    expect(Route::has('sensorthings.Datastreams.destroy'))->toBeTrue();
});

it('does not register double-prefixed Datastreams names', function (): void {
    expect(Route::has('sensorthings.sensorthings.Datastreams.index'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Datastreams.show'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Datastreams.store'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Datastreams.update'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Datastreams.replace'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Datastreams.destroy'))->toBeFalse();
});

it('registers the nested Things.Datastreams.index route under the sensorthings.{From}.{To}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Things.Datastreams.index'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.Things.Datastreams.index'))->toBeFalse();
});

it('registers the nested Sensors.Datastreams.index route under the sensorthings.{From}.{To}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Sensors.Datastreams.index'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.Sensors.Datastreams.index'))->toBeFalse();
});

it('registers the nested ObservedProperties.Datastreams.index route under the sensorthings.{From}.{To}.{action} contract', function (): void {
    expect(Route::has('sensorthings.ObservedProperties.Datastreams.index'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.ObservedProperties.Datastreams.index'))->toBeFalse();
});

it('registers FeaturesOfInterest routes under the single sensorthings.{Set}.{action} contract', function (): void {
    expect(Route::has('sensorthings.FeaturesOfInterest.index'))->toBeTrue();
    expect(Route::has('sensorthings.FeaturesOfInterest.show'))->toBeTrue();
    expect(Route::has('sensorthings.FeaturesOfInterest.store'))->toBeTrue();
    expect(Route::has('sensorthings.FeaturesOfInterest.update'))->toBeTrue();
    expect(Route::has('sensorthings.FeaturesOfInterest.replace'))->toBeTrue();
    expect(Route::has('sensorthings.FeaturesOfInterest.destroy'))->toBeTrue();
});

it('does not register double-prefixed FeaturesOfInterest names', function (): void {
    expect(Route::has('sensorthings.sensorthings.FeaturesOfInterest.index'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.FeaturesOfInterest.show'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.FeaturesOfInterest.store'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.FeaturesOfInterest.update'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.FeaturesOfInterest.replace'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.FeaturesOfInterest.destroy'))->toBeFalse();
});

it('registers Observations routes under the single sensorthings.{Set}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Observations.index'))->toBeTrue();
    expect(Route::has('sensorthings.Observations.show'))->toBeTrue();
    expect(Route::has('sensorthings.Observations.store'))->toBeTrue();
    expect(Route::has('sensorthings.Observations.update'))->toBeTrue();
    expect(Route::has('sensorthings.Observations.replace'))->toBeTrue();
    expect(Route::has('sensorthings.Observations.destroy'))->toBeTrue();
});

it('does not register double-prefixed Observations names', function (): void {
    expect(Route::has('sensorthings.sensorthings.Observations.index'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Observations.show'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Observations.store'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Observations.update'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Observations.replace'))->toBeFalse();
    expect(Route::has('sensorthings.sensorthings.Observations.destroy'))->toBeFalse();
});

it('registers the nested Datastreams.Observations.index route under the sensorthings.{From}.{To}.{action} contract', function (): void {
    expect(Route::has('sensorthings.Datastreams.Observations.index'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.Datastreams.Observations.index'))->toBeFalse();
});

it('registers the nested FeaturesOfInterest.Observations.index route under the sensorthings.{From}.{To}.{action} contract', function (): void {
    expect(Route::has('sensorthings.FeaturesOfInterest.Observations.index'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.FeaturesOfInterest.Observations.index'))->toBeFalse();
});

it('registers the singleton inverse Observations.FeatureOfInterest.show route under the sensorthings.{From}.{To}.{action} contract', function (): void {
    // OGC § 8.2.7 — Observations({id})/FeatureOfInterest is the first
    // singleton-nested adopter of ADR-0008 with `$routeAction = 'show'`.
    expect(Route::has('sensorthings.Observations.FeatureOfInterest.show'))->toBeTrue();
    expect(Route::has('sensorthings.sensorthings.Observations.FeatureOfInterest.show'))->toBeFalse();
});
