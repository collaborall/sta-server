<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\CoreSensingScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\CudScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\ExpandScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\FilterScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\OrderByScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\RequestEncodingScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\ResourcePathScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\ResponseEncodingScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\Scenarios\SelectScenario;
use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Collaborall\TestbedSensordataServer\Services\Conformance\Status;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;

/*
 * STA-013 — drive each scenario against a Laravel HTTP fake. Each test
 * stubs the canonical happy-path responses and asserts the scenario
 * rolls up to pass; an inverted stub asserts a failure surfaces.
 */

/**
 * @param array<string, mixed> $stubs
 * @return array{0: HttpFactory, 1: StaClient}
 */
function fakeClient(array $stubs): array
{
    $http = new HttpFactory;
    $http->fake($stubs);

    return [$http, new StaClient($http, 'http://localhost:8000/v1.1/')];
}

/**
 * @return array<string, mixed>
 */
function capabilitiesBody(): array
{
    return [
        'value' => [
            ['name' => 'Things'],
            ['name' => 'Locations'],
            ['name' => 'HistoricalLocations'],
            ['name' => 'Datastreams'],
            ['name' => 'Sensors'],
            ['name' => 'ObservedProperties'],
            ['name' => 'Observations'],
            ['name' => 'FeaturesOfInterest'],
        ],
    ];
}

it('CoreSensingScenario passes when the capabilities + entity sets all respond 200', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/' => Http::response(capabilitiesBody()),
        'http://localhost:8000/v1.1/*' => Http::response(['value' => []]),
    ]);

    $result = (new CoreSensingScenario)->run($sta);

    expect($result->status)->toBe(Status::Pass);
});

it('CoreSensingScenario fails when an entity set returns 500', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/' => Http::response(capabilitiesBody()),
        'http://localhost:8000/v1.1/Things' => Http::response('boom', 500),
        'http://localhost:8000/v1.1/*' => Http::response(['value' => []]),
    ]);

    $result = (new CoreSensingScenario)->run($sta);

    expect($result->status)->toBe(Status::Fail);
});

it('ResourcePathScenario passes when POST/GET/404/DELETE all behave correctly', function (): void {
    $created = ['@iot.id' => 42, '@iot.selfLink' => 'http://localhost:8000/v1.1/Things(42)'];

    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things(999999999)' => Http::response(['error' => ['code' => 'STA-404']], 404),
        'http://localhost:8000/v1.1/Things(42)' => Http::sequence()
            ->push($created, 200)
            ->push(null, 200), // DELETE
        'http://localhost:8000/v1.1/Things' => Http::response($created, 201),
    ]);

    $result = (new ResourcePathScenario)->run($sta);

    expect($result->status)->toBe(Status::Pass);
});

it('RequestEncodingScenario passes when missing-field POSTs return 4xx with error envelope', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things' => Http::response(['error' => ['code' => 'STA-422']], 422),
    ]);

    $result = (new RequestEncodingScenario)->run($sta);

    expect($result->status)->toBe(Status::Pass);
});

it('RequestEncodingScenario fails when the server accepts an invalid payload with 201', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things' => Http::response(['@iot.id' => 1], 201),
    ]);

    $result = (new RequestEncodingScenario)->run($sta);

    expect($result->status)->toBe(Status::Fail);
});

it('ResponseEncodingScenario passes when /Things carries @iot.count and items have @iot.id', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things' => Http::response([
            'value' => [['@iot.id' => 1, '@iot.selfLink' => 'http://.../Things(1)']],
            '@iot.count' => 1,
        ]),
    ]);

    $result = (new ResponseEncodingScenario)->run($sta);

    expect($result->status)->toBe(Status::Pass);
});

it('ResponseEncodingScenario fails when @iot.count is missing', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things' => Http::response(['value' => []]),
    ]);

    $result = (new ResponseEncodingScenario)->run($sta);

    expect($result->status)->toBe(Status::Fail);
});

it('CudScenario passes when POST/PATCH/DELETE/404 round-trip succeeds', function (): void {
    $created = ['@iot.id' => 7];

    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things' => Http::response($created, 201, ['Location' => 'http://.../Things(7)']),
        'http://localhost:8000/v1.1/Things(7)' => Http::sequence()
            ->push(null, 204) // PATCH
            ->push(null, 204) // DELETE
            ->push(['error' => ['code' => 'STA-404']], 404), // GET after delete
    ]);

    $result = (new CudScenario)->run($sta);

    expect($result->status)->toBe(Status::Pass);
});

it('FilterScenario passes on a matched eq + a 400 on malformed input', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things?%24filter=name%20eq*' => Http::response(['value' => []]),
        'http://localhost:8000/v1.1/Things?%24filter=eq' => Http::response(['error' => ['code' => 'STA-400']], 400),
    ]);

    $result = (new FilterScenario)->run($sta);

    expect($result->status)->toBe(Status::Pass);
});

it('ExpandScenario passes on a valid Datastreams expand + 400 on unknown', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things?%24expand=Datastreams' => Http::response(['value' => []]),
        'http://localhost:8000/v1.1/Things?%24expand=Unknown' => Http::response(['error' => ['code' => 'STA-400']], 400),
    ]);

    $result = (new ExpandScenario)->run($sta);

    expect($result->status)->toBe(Status::Pass);
});

it('OrderByScenario passes on a valid name asc + 400 on unknown property', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things?%24orderby=name%20asc' => Http::response(['value' => []]),
        'http://localhost:8000/v1.1/Things?%24orderby=noSuchProperty%20asc' => Http::response(['error' => ['code' => 'STA-400']], 400),
    ]);

    $result = (new OrderByScenario)->run($sta);

    expect($result->status)->toBe(Status::Pass);
});

it('SelectScenario passes on a valid name projection + 400 on unknown property', function (): void {
    [, $sta] = fakeClient([
        'http://localhost:8000/v1.1/Things?%24select=name' => Http::response(['value' => []]),
        'http://localhost:8000/v1.1/Things?%24select=noSuchProperty' => Http::response(['error' => ['code' => 'STA-400']], 400),
    ]);

    $result = (new SelectScenario)->run($sta);

    expect($result->status)->toBe(Status::Pass);
});

it('every scenario surfaces uncaught exceptions as a failed assertion', function (): void {
    $http = new HttpFactory;
    $http->fake(function (): never {
        throw new RuntimeException('connection refused');
    });
    $sta = new StaClient($http, 'http://localhost:8000/v1.1/');

    $result = (new CoreSensingScenario)->run($sta);

    expect($result->status)->toBe(Status::Fail);
    expect($result->totalCount())->toBeGreaterThan(0);
});
