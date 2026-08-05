<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Factories\ObservedPropertyFactory;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, observed_properties RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('PATCH updates only the supplied fields', function (): void {
    $observedProperty = ObservedPropertyFactory::create([
        'name' => 'Original',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'Original description',
        'properties' => ['vocab' => 'QUDT'],
    ]);

    $response = $this->patchJson('/v1.1/ObservedProperties('.$observedProperty->id.')', [
        'description' => 'Updated description',
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Original');
    expect($body['definition'])->toBe('http://qudt.org/vocab/quantitykind/AirTemperature');
    expect($body['description'])->toBe('Updated description');
    expect($body['properties'])->toBe(['vocab' => 'QUDT']);
})->group('integration');

it('PATCH can swap the definition URL', function (): void {
    $observedProperty = ObservedPropertyFactory::create([
        'name' => 'DefSwap',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
    ]);

    $response = $this->patchJson('/v1.1/ObservedProperties('.$observedProperty->id.')', [
        'definition' => 'http://qudt.org/vocab/quantitykind/RelativeHumidity',
    ]);

    $response->assertOk();
    expect(sta($response)->body()['definition'])->toBe('http://qudt.org/vocab/quantitykind/RelativeHumidity');
})->group('integration');

it('PATCH on a missing entity returns STA-404', function (): void {
    $response = $this->patchJson('/v1.1/ObservedProperties(999999)', ['name' => 'X']);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');

it('PATCH with invalid name returns STA-422', function (): void {
    $observedProperty = ObservedPropertyFactory::create([
        'name' => 'X',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
    ]);

    $response = $this->patchJson('/v1.1/ObservedProperties('.$observedProperty->id.')', [
        'name' => '',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('PATCH with a non-URI definition (no scheme) returns STA-422', function (): void {
    $observedProperty = ObservedPropertyFactory::create([
        'name' => 'X',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
    ]);

    $response = $this->patchJson('/v1.1/ObservedProperties('.$observedProperty->id.')', [
        'definition' => 'not-a-url',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('definition');
})->group('integration');

it('PUT replaces all fields, resetting omitted nullable properties', function (): void {
    $observedProperty = ObservedPropertyFactory::create([
        'name' => 'Original',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'Old description',
        'properties' => ['vocab' => 'QUDT'],
    ]);

    $response = $this->putJson('/v1.1/ObservedProperties('.$observedProperty->id.')', [
        'name' => 'Replaced',
        'definition' => 'http://qudt.org/vocab/quantitykind/RelativeHumidity',
        'description' => 'Replaced description',
    ]);

    $response->assertOk();
    $body = sta($response)->body();
    expect($body['name'])->toBe('Replaced');
    expect($body['definition'])->toBe('http://qudt.org/vocab/quantitykind/RelativeHumidity');
    expect($body['description'])->toBe('Replaced description');
    // properties were omitted on PUT, reset to OGC Map {} shape
    expect($body['properties'])->toBe([]);
})->group('integration');

it('PUT without required name returns STA-422', function (): void {
    $observedProperty = ObservedPropertyFactory::create([
        'name' => 'X',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
    ]);

    $response = $this->putJson('/v1.1/ObservedProperties('.$observedProperty->id.')', [
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
    ]);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
    expect(sta($response)->errorTarget())->toBe('name');
})->group('integration');

it('PUT on a missing entity returns STA-404', function (): void {
    $response = $this->putJson('/v1.1/ObservedProperties(999999)', [
        'name' => 'X',
        'definition' => 'http://qudt.org/vocab/quantitykind/AirTemperature',
        'description' => 'd',
    ]);

    $response->assertStatus(404);
    expect(sta($response)->errorCode())->toBe('STA-404');
})->group('integration');
