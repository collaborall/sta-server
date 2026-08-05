<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Thin OGC-aware HTTP wrapper used by the conformance scenarios.
 *
 * The client speaks only the OGC SensorThings URL grammar (parentheses
 * for ids) and emits the spec-mandated Accept/Content-Type. It does not
 * model OData on the URL side — scenarios that need `$filter` etc. pass
 * the raw query string. Errors are returned as a {@see Response} rather
 * than thrown so scenarios can assert on 4xx/5xx outcomes directly.
 *
 * STA-013 — replaces the ad-hoc curl harness that STA-002 through
 * STA-010 used during the manual oracle runtime diffs. The scenarios
 * inject this client; tests inject a fake factory that records calls.
 */
final readonly class StaClient
{
    public function __construct(
        private HttpFactory $http,
        private string $baseUrl,
        private float $timeoutSeconds = 10.0,
        // reason: a gated deployment requires a Bearer token for every
        // request (STA read/write abilities). When null the client sends no
        // Authorization header — unchanged behaviour for open test servers.
        private ?string $token = null,
    ) {}

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * @param array<string,string|int|bool> $query
     */
    public function get(string $path, array $query = []): Response
    {
        return $this->request()->get($this->resolve($path), $query);
    }

    /**
     * @param array<string,mixed> $body
     */
    public function post(string $path, array $body): Response
    {
        return $this->request()->post($this->resolve($path), $body);
    }

    /**
     * @param array<string,mixed> $body
     */
    public function patch(string $path, array $body): Response
    {
        return $this->request()->patch($this->resolve($path), $body);
    }

    public function delete(string $path): Response
    {
        return $this->request()->delete($this->resolve($path));
    }

    /**
     * Reachability probe used by the oracle diff path: returns false when
     * the configured base URL refuses connection within the timeout. The
     * scenarios treat an unreachable reference server as "skip the diff" rather than
     * "fail" because the reference server's docker-compose is operator-controlled.
     */
    public function reachable(): bool
    {
        try {
            $response = $this->withAuth(
                $this->http
                    ->timeout($this->timeoutSeconds)
                    ->connectTimeout(min($this->timeoutSeconds, 2.0))
            )->get($this->baseUrl);

            return $response->status() < 500;
        } catch (ConnectionException) {
            return false;
        } catch (Throwable) {
            // reason: Laravel's HTTP fake propagates closure exceptions
            // through the same path as Guzzle ConnectionException's. We
            // collapse anything thrown by the transport into "not
            // reachable" so the runner exits cleanly with code 2.
            return false;
        }
    }

    private function request(): PendingRequest
    {
        return $this->withAuth(
            $this->http
                ->withHeaders([
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ])
                ->timeout($this->timeoutSeconds)
                ->connectTimeout(min($this->timeoutSeconds, 2.0))
        );
    }

    /**
     * Attach the Bearer token when configured so runs against a gated
     * deployment authenticate; a no-op when no token was supplied.
     */
    private function withAuth(PendingRequest $request): PendingRequest
    {
        if ($this->token === null || $this->token === '') {
            return $request;
        }

        return $request->withToken($this->token);
    }

    private function resolve(string $path): string
    {
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return rtrim($this->baseUrl, '/').'/'.ltrim($path, '/');
    }
}
