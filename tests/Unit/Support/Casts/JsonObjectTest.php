<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Support\Casts\JsonObject;
use Illuminate\Database\Eloquent\Model;

/*
 * Locks the OGC Map-shape contract documented in ADR-0006. Future entities
 * (Location, Sensor, ObservedProperty, Datastream, FeatureOfInterest,
 * Observation, HistoricalLocation) all reuse this cast, so the unit tests
 * here are the authoritative spec for every Map-typed JSON column.
 */

function jsonObjectModel(): Model
{
    return new class extends Model {};
}

it('get() returns null when the raw value is null', function (): void {
    $cast = new JsonObject;

    expect($cast->get(jsonObjectModel(), 'properties', null, []))->toBeNull();
});

it('get() decodes a JSONB {} string into stdClass so it re-encodes as {}', function (): void {
    $cast = new JsonObject;

    $value = $cast->get(jsonObjectModel(), 'properties', '{}', []);

    expect($value)->toBeInstanceOf(stdClass::class);
    expect(json_encode($value))->toBe('{}');
});

it('get() decodes a populated JSONB string into an associative array', function (): void {
    $cast = new JsonObject;

    $value = $cast->get(jsonObjectModel(), 'properties', '{"serial":"PT-1","alt":12}', []);

    expect($value)->toBe(['serial' => 'PT-1', 'alt' => 12]);
    expect(json_encode($value))->toBe('{"serial":"PT-1","alt":12}');
});

it('get() passes through an already-decoded stdClass', function (): void {
    $cast = new JsonObject;
    $obj = (object) ['foo' => 'bar'];

    expect($cast->get(jsonObjectModel(), 'properties', $obj, []))->toBe($obj);
});

it('get() normalises an already-decoded array via the same Map rules', function (): void {
    $cast = new JsonObject;

    expect($cast->get(jsonObjectModel(), 'properties', [], []))->toBeInstanceOf(stdClass::class);
    expect($cast->get(jsonObjectModel(), 'properties', ['a' => 1], []))->toBe(['a' => 1]);
});

it('get() returns null for unsupported scalar input', function (): void {
    $cast = new JsonObject;

    expect($cast->get(jsonObjectModel(), 'properties', 42, []))->toBeNull();
});

it('get() returns null for malformed JSON', function (): void {
    $cast = new JsonObject;

    expect($cast->get(jsonObjectModel(), 'properties', '{not valid', []))->toBeNull();
});

it('get() returns null when the decoded value is a JSON scalar', function (): void {
    $cast = new JsonObject;

    expect($cast->get(jsonObjectModel(), 'properties', '"plain string"', []))->toBeNull();
});

it('set() encodes null as null so the column stays nullable', function (): void {
    $cast = new JsonObject;

    expect($cast->set(jsonObjectModel(), 'properties', null, []))->toBeNull();
});

it('set() encodes an empty stdClass as literal {} for the OGC Map shape', function (): void {
    $cast = new JsonObject;

    expect($cast->set(jsonObjectModel(), 'properties', new stdClass, []))->toBe('{}');
});

it('set() encodes a populated stdClass as a JSON object', function (): void {
    $cast = new JsonObject;

    $encoded = $cast->set(jsonObjectModel(), 'properties', (object) ['foo' => 'bar'], []);

    expect($encoded)->toBe('{"foo":"bar"}');
});

it('set() encodes an empty array as literal {}', function (): void {
    $cast = new JsonObject;

    expect($cast->set(jsonObjectModel(), 'properties', [], []))->toBe('{}');
});

it('set() encodes a populated associative array as a JSON object', function (): void {
    $cast = new JsonObject;

    expect($cast->set(jsonObjectModel(), 'properties', ['a' => 1, 'b' => 2], []))
        ->toBe('{"a":1,"b":2}');
});

it('set() passes through pre-encoded JSON strings unchanged', function (): void {
    $cast = new JsonObject;

    expect($cast->set(jsonObjectModel(), 'properties', '{"serial":"abc"}', []))
        ->toBe('{"serial":"abc"}');
});

it('set() encodes a non-JSON string as a JSON string value', function (): void {
    $cast = new JsonObject;

    expect($cast->set(jsonObjectModel(), 'properties', 'not json', []))
        ->toBe('"not json"');
});

it('set() encodes scalar values via json_encode as a defensive fallback', function (): void {
    $cast = new JsonObject;

    expect($cast->set(jsonObjectModel(), 'properties', 42, []))->toBe('42');
});
