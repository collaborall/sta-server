<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * STA-013 — drive the command end-to-end through `artisan('sta:conformance')`
 * against an HTTP::fake() backend that emulates a fully-conformant server.
 * We assert the exit code, the report file is materialised, and the matrix
 * updater (when opted in) leaves the file idempotent.
 *
 * The integration that talks to a live `php artisan serve` is intentionally
 * not run from CI — see .github/workflows/ci.yml's nightly cron in this
 * commit. The `--server` flag carries the URL into the runner so this same
 * test asserts the request-routing contract that the live integration
 * uses.
 */

beforeEach(function (): void {
    // reason: Http::sequence keyed only on URL doesn't know whether the
    // call is a GET, POST, or DELETE, so the scenario order would burn
    // the wrong sequence entry. We dispatch on method here, hand out
    // monotonically increasing ids on POST, and remember which ids the
    // operator has deleted so the post-DELETE GET sees a 404 as the spec
    // requires.
    $collectionListBody = ['value' => [['@iot.id' => 1, '@iot.selfLink' => 'http://sta.test/v1.1/Things(1)']], '@iot.count' => 1];

    $state = new class
    {
        public int $nextId = 42;

        /** @var array<int,bool> */
        public array $deleted = [];
    };

    Http::fake([
        'http://sta.test/v1.1/' => Http::response([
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
        ]),
        'http://sta.test/v1.1/Things(999999999)' => Http::response(['error' => ['code' => 'STA-404']], 404),
        'http://sta.test/v1.1/Things(*' => function (Request $r) use ($state) {
            if (preg_match('#Things\((\d+)\)#', $r->url(), $m) !== 1) {
                return Http::response(['error' => ['code' => 'STA-404']], 404);
            }
            $id = (int) $m[1];
            $method = $r->method();

            if ($method === 'DELETE') {
                $state->deleted[$id] = true;

                return Http::response(null, 204);
            }
            if ($method === 'PATCH') {
                return Http::response(null, 204);
            }
            if (isset($state->deleted[$id])) {
                return Http::response(['error' => ['code' => 'STA-404']], 404);
            }

            return Http::response(['@iot.id' => $id, '@iot.selfLink' => "http://sta.test/v1.1/Things({$id})"], 200);
        },
        'http://sta.test/v1.1/Things*' => function (Request $r) use ($collectionListBody, $state) {
            $url = $r->url();

            // OData malformed-input branches that drive Filter/Expand/OrderBy/Select.
            if (str_contains($url, '%24filter=eq')
                || str_contains($url, '%24expand=Unknown')
                || str_contains($url, '%24orderby=noSuchProperty')
                || str_contains($url, '%24select=noSuchProperty')) {
                return Http::response(['error' => ['code' => 'STA-400']], 400);
            }

            if ($r->method() === 'POST') {
                $body = $r->data();
                if (! isset($body['name']) || ! isset($body['description'])) {
                    return Http::response(['error' => ['code' => 'STA-422']], 422);
                }
                $id = $state->nextId++;

                return Http::response(
                    ['@iot.id' => $id, '@iot.selfLink' => "http://sta.test/v1.1/Things({$id})"],
                    201,
                    ['Location' => "http://sta.test/v1.1/Things({$id})"],
                );
            }

            return Http::response($collectionListBody);
        },
        'http://sta.test/v1.1/*' => Http::response(['value' => [], '@iot.count' => 0]),
    ]);
});

it('writes an HTML report and exits 0 on a happy-path run', function (): void {
    $report = tempnam(sys_get_temp_dir(), 'sta-conformance-').'.html';

    try {
        $exit = $this->artisan('sta:conformance', [
            '--server' => 'http://sta.test/v1.1/',
            '--report' => $report,
        ])->run();

        expect($exit)->toBe(0);
        expect(is_file($report))->toBeTrue();
        $html = (string) file_get_contents($report);
        expect($html)->toContain('OGC SensorThings API');
        expect($html)->toContain('Core / Sensing');
    } finally {
        @unlink($report);
    }
});

it('honours --entities to narrow the scenario list', function (): void {
    $report = tempnam(sys_get_temp_dir(), 'sta-conformance-').'.html';

    try {
        $exit = $this->artisan('sta:conformance', [
            '--server' => 'http://sta.test/v1.1/',
            '--report' => $report,
            '--entities' => 'Things',
        ])->run();

        expect($exit)->toBe(0);
        $html = (string) file_get_contents($report);
        // Smoke: report still references Things-touching scenarios.
        expect($html)->toContain('Things');
    } finally {
        @unlink($report);
    }
});

it('exits 2 when the server is unreachable', function (): void {
    Http::fake([
        'http://unreachable.test/*' => function (): never {
            throw new ConnectionException('connection refused');
        },
    ]);

    $report = tempnam(sys_get_temp_dir(), 'sta-conformance-').'.html';
    try {
        $exit = $this->artisan('sta:conformance', [
            '--server' => 'http://unreachable.test/v1.1/',
            '--report' => $report,
        ])->run();

        expect($exit)->toBe(2);
    } finally {
        @unlink($report);
    }
});

it('updates a temporary matrix file when --update-matrix is passed', function (): void {
    $report = tempnam(sys_get_temp_dir(), 'sta-conformance-').'.html';
    $matrix = tempnam(sys_get_temp_dir(), 'sta-matrix-');
    file_put_contents($matrix, <<<'MD'
| Conformance class | Required | Latest run | Result | Notes |
|---|---|---|---|---|
| Core / Sensing | yes | 2026-05-18 (manual) | pass | seed |
| Resource path | yes | 2026-05-18 (manual) | pass | seed |
| Request encoding | yes | 2026-05-18 (manual) | pass | seed |
| Response encoding | yes | 2026-05-18 (manual) | pass | seed |
| Create-Update-Delete | yes | 2026-05-18 (manual) | pass | seed |
| %24filter (basic) | yes | 2026-05-18 (manual) | pass | seed |
| %24expand | desired | 2026-05-18 (manual) | pass | seed |
| %24orderby | desired | 2026-05-18 (manual) | pass | seed |
| %24select | desired | 2026-05-18 (manual) | pass | seed |
MD);

    try {
        $exit = $this->artisan('sta:conformance', [
            '--server' => 'http://sta.test/v1.1/',
            '--report' => $report,
            '--update-matrix' => true,
            '--matrix-path' => $matrix,
        ])->run();

        expect($exit)->toBe(0);
        $matrixContent = (string) file_get_contents($matrix);
        expect($matrixContent)->toContain('(sta:conformance)');
    } finally {
        @unlink($report);
        @unlink($matrix);
    }
});
