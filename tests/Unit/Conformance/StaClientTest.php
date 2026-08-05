<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\Conformance\StaClient;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;

/*
 * STA-013 — direct probe of the StaClient wrapper. The integration test
 * already covers the happy path; we pin down the edge cases here so the
 * Throwable→reachable() collapse and the absolute-URL shortcut are not
 * lost to a future refactor.
 */

it('baseUrl returns the constructor-supplied base URL verbatim', function (): void {
    $client = new StaClient(new HttpFactory, 'http://sta.example/v1.1/');
    expect($client->baseUrl())->toBe('http://sta.example/v1.1/');
});

it('reachable returns true when the probe responds < 500', function (): void {
    $factory = new HttpFactory;
    $factory->fake([
        'http://sta.example/v1.1/' => $factory::response(['value' => []], 200),
    ]);

    $client = new StaClient($factory, 'http://sta.example/v1.1/');
    expect($client->reachable())->toBeTrue();
});

it('reachable returns false when the transport throws an arbitrary Throwable', function (): void {
    $factory = new HttpFactory;
    $factory->fake(function (): never {
        throw new RuntimeException('not a Guzzle ConnectionException');
    });

    $client = new StaClient($factory, 'http://sta.example/v1.1/');
    expect($client->reachable())->toBeFalse();
});

it('resolve leaves absolute URLs untouched when the scenario passes them through', function (): void {
    $factory = new HttpFactory;
    $sent = [];
    $factory->fake([
        'http://other.example/v1.1/Things' => $factory::response(['value' => []], 200),
    ]);

    $client = new StaClient($factory, 'http://sta.example/v1.1/');
    $response = $client->get('http://other.example/v1.1/Things');
    expect($response->status())->toBe(200);

    $factory->assertSent(function (Request $r) use (&$sent): bool {
        $sent[] = $r->url();

        return true;
    });
    expect($sent)->toContain('http://other.example/v1.1/Things');
});

it('resolve accepts https absolute URLs as well', function (): void {
    $factory = new HttpFactory;
    $factory->fake([
        'https://secure.example/v1.1/Things' => $factory::response(['value' => []], 200),
    ]);

    $client = new StaClient($factory, 'http://sta.example/v1.1/');
    $response = $client->get('https://secure.example/v1.1/Things');
    expect($response->status())->toBe(200);
});

it('POST/PATCH/DELETE all route through the wrapper', function (): void {
    $factory = new HttpFactory;
    $factory->fake([
        'http://sta.example/v1.1/Things*' => $factory::response(['@iot.id' => 1], 201),
    ]);

    $client = new StaClient($factory, 'http://sta.example/v1.1/');
    expect($client->post('Things', ['name' => 'x'])->status())->toBe(201);
    expect($client->patch('Things(1)', ['name' => 'y'])->status())->toBe(201);
    expect($client->delete('Things(1)')->status())->toBe(201);
});
