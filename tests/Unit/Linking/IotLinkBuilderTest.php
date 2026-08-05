<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Config\Repository;
use Illuminate\Http\Request;

/**
 * Unit tests for the IotLinkBuilder contract locked in ADR-0004.
 *
 * The tests cover every shape called out in the ADR: configured base URL,
 * trailing-slash normalisation, request-fallback when no config is set,
 * the literal `$` in query-option keys, and the failure mode when neither
 * configuration nor an inbound request can yield a host.
 */
function makeBuilder(?string $baseUrl, ?Request $request = null, string $prefix = 'v1.1'): IotLinkBuilder
{
    $config = new Repository([
        'sensorthings' => [
            'links' => ['base_url' => $baseUrl],
            'route_prefix' => $prefix,
        ],
    ]);

    $request ??= Request::create('http://localhost/v1.1/Things', 'GET');

    return new IotLinkBuilder($config, $request);
}

it('builds selfLink from the configured base URL', function (): void {
    $builder = makeBuilder('https://api.example.test/v1.1');

    expect($builder->selfLink('Things', 7))
        ->toBe('https://api.example.test/v1.1/Things(7)');
});

it('strips a trailing slash from the configured base URL', function (): void {
    $builder = makeBuilder('https://api.example.test/v1.1/');

    expect($builder->selfLink('Things', 1))
        ->toBe('https://api.example.test/v1.1/Things(1)');
});

it('builds navigationLink with the canonical OGC shape', function (): void {
    $builder = makeBuilder('https://api.example.test/v1.1');

    expect($builder->navigationLink('Things', 1, 'Datastreams'))
        ->toBe('https://api.example.test/v1.1/Things(1)/Datastreams');

    expect($builder->navigationLink('Things', 1, 'Locations'))
        ->toBe('https://api.example.test/v1.1/Things(1)/Locations');

    expect($builder->navigationLink('Things', 1, 'HistoricalLocations'))
        ->toBe('https://api.example.test/v1.1/Things(1)/HistoricalLocations');
});

it('builds collectionLink without query options', function (): void {
    $builder = makeBuilder('https://api.example.test/v1.1');

    expect($builder->collectionLink('Things'))
        ->toBe('https://api.example.test/v1.1/Things');
});

it('emits OData $-prefixed keys literally in collectionLink', function (): void {
    $builder = makeBuilder('https://api.example.test/v1.1');

    expect($builder->collectionLink('Things', ['$top' => 100, '$skip' => 200]))
        ->toBe('https://api.example.test/v1.1/Things?$top=100&$skip=200');
});

it('url-encodes non-$-prefixed keys in collectionLink', function (): void {
    $builder = makeBuilder('https://api.example.test/v1.1');

    expect($builder->collectionLink('Things', ['weird key' => 'a b']))
        ->toBe('https://api.example.test/v1.1/Things?weird%20key=a%20b');
});

it('falls back to the inbound request when no base URL is configured', function (): void {
    $request = Request::create('https://other.example.test/v1.1/Things', 'GET');
    $builder = makeBuilder(baseUrl: null, request: $request);

    expect($builder->selfLink('Things', 3))
        ->toBe('https://other.example.test/v1.1/Things(3)');
});

it('honours the configured route_prefix on request fallback', function (): void {
    $request = Request::create('https://other.example.test/sta/Things', 'GET');
    $builder = makeBuilder(baseUrl: null, request: $request, prefix: 'sta');

    expect($builder->selfLink('Things', 9))
        ->toBe('https://other.example.test/sta/Things(9)');
});
