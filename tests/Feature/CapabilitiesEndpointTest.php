<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;

it('lists the OGC core entity sets first, in reference-implementation order', function (): void {
    /** @var TestResponse $response */
    $response = $this->getJson('/v1.1/');

    $response->assertOk();
    $response->assertHeader('content-type', 'application/json;charset=UTF-8');

    $body = sta($response)->body();

    expect($body)->toHaveKey('value');

    $names = array_map(
        static fn (array $row): string => is_string($row['name'] ?? null) ? $row['name'] : '',
        sta($response)->value(),
    );

    // The eight OGC core sets lead the list, in the fixed reference order.
    expect(array_slice($names, 0, 8))->toBe([
        'Things',
        'Locations',
        'HistoricalLocations',
        'Datastreams',
        'Sensors',
        'ObservedProperties',
        'Observations',
        'FeaturesOfInterest',
    ]);
});

it('advertises every registered entity set so the list matches the routes', function (): void {
    // Derive the source of truth the same way the controller does: the
    // top-level `.index` collection routes the router actually serves. The
    // service root must advertise exactly these — no more, no less — so a
    // client can discover every reachable entity set (e.g. TaskingCapabilities).
    $registered = collect(app('router')->getRoutes()->getRoutes())
        ->map(static fn ($route): ?string => $route->getName())
        ->filter(static fn (?string $name): bool => $name !== null
            && preg_match('/^sensorthings\.([A-Za-z]+)\.index$/', $name) === 1)
        ->map(static fn (string $name): string => explode('.', $name)[1])
        ->unique()
        ->values()
        ->all();

    $response = $this->getJson('/v1.1/');
    $response->assertOk();

    $names = array_map(
        static fn (array $row): string => is_string($row['name'] ?? null) ? $row['name'] : '',
        sta($response)->value(),
    );

    expect($names)->toHaveCount(count($registered));

    sort($registered);
    $sortedNames = $names;
    sort($sortedNames);
    expect($sortedNames)->toBe($registered);

    // The concrete regression: TaskingCapabilities works but was omitted.
    expect($names)->toContain('TaskingCapabilities');
});

it('builds absolute URLs from the configured base_url', function (): void {
    config()->set('sensorthings.links.base_url', 'https://api.example.test/v1.1');

    $response = $this->getJson('/v1.1/');

    $response->assertOk();

    foreach (sta($response)->value() as $row) {
        expect($row['url'])->toStartWith('https://api.example.test/v1.1/');
    }
});

it('rejects unsupported query options on the service root with STA-400', function (): void {
    $response = $this->getJson('/v1.1/?$filter=name%20eq%20%27x%27');

    $response->assertStatus(400);

    $body = sta($response)->body();

    expect($body)->toHaveKey('error');
    expect(sta($response)->errorCode())->toBe('STA-400');
    expect(sta($response)->errorTarget())->toBe('$filter');
});

it('advertises OGC SensorThings v1.1 conformance class IRIs', function (): void {
    $body = sta($this->getJson('/v1.1/'))->body();

    expect($body)
        ->toHaveKey('serverSettings.conformance')
        ->and($body['serverSettings']['conformance'])
        ->toBeArray()
        ->not->toBeEmpty();

    foreach ($body['serverSettings']['conformance'] as $iri) {
        expect($iri)->toStartWith('http://www.opengis.net/spec/iot_sensing/1.1/');
    }
});
