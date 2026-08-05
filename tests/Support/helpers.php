<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Support\StaResponse;
use Illuminate\Testing\TestResponse;

if (! function_exists('sta')) {
    /**
     * Test-suite chokepoint: wrap a Laravel `TestResponse` in our typed
     * accessor so the rest of the suite never has to touch the
     * `mixed`-typed `TestResponse::json()`. The `mixed` parameter type
     * is intentional - Pest closures bind `$this` to PHPUnit's base
     * `TestCase`, so request helpers return `mixed`; this is the one
     * call site that swallows that and asserts the concrete type.
     *
     * @see StaResponse
     * @see lessons-learned/sta-server.md - STA-014 baseline cluster #1.
     */
    function sta(mixed $response): StaResponse
    {
        if (! $response instanceof TestResponse) {
            throw new InvalidArgumentException(
                'sta() expects an Illuminate\\Testing\\TestResponse, got '
                .(get_debug_type($response))
            );
        }

        return new StaResponse($response);
    }
}
