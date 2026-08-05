<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Exceptions\ConnectorProxyException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Server-side read/write proxy for an on-prem STA Connector's `/admin/*`
 * management API (docs/management-api-spec.md §11 reads, §1.2 writes / CONN-2).
 *
 * The STA Portal cannot call a connector's admin surface directly — the
 * connector's admin token is a server-side secret and the connector lives on
 * a private network. This controller forwards portal reads AND source-
 * provisioning writes to the connector keyed by `connectorId` (= the connector
 * Thing's `name`), resolving `base_url` + `admin_token` from
 * `config('sensorthings.connectors.<id>')`.
 *
 * Auth model (mirrors the connector's own spec §1.5):
 *   - every `/admin/*` route is forwarded with `Authorization: Bearer
 *     <admin_token>` EXCEPT `GET /admin/connector/info`, which the connector
 *     serves ungated — {@see info} omits the bearer.
 *   - the admin token is read here only and is NEVER echoed into a response.
 *
 * Reads use safe verbs (host `StaGate` gates them `sta.read`); the CONN-2
 * writes ({@see createSource} … {@see resyncSource}) use unsafe verbs and are
 * gated `sta.write`. None is on the gate's `BYPASS_ROUTES` list. Reads forward
 * the inbound query string and retry ONCE on an upstream 408; writes forward
 * the JSON body and never retry (write verbs are not safe to replay). Both
 * return the connector's JSON body unchanged with its status. Failures are
 * shaped into the package's OGC error envelope:
 *   - unknown / unconfigured connector  → STA-404 (NotFoundException)
 *   - missing admin token (gated route) → STA-502-CONNECTOR target=config
 *   - connector unreachable             → STA-502-CONNECTOR target=transport
 *   - connector answered non-2xx        → forwarded verbatim (status + body)
 */
final readonly class ConnectorProxyController
{
    /**
     * Upstream timeout fallback (seconds) when a connector block omits
     * `default_timeout`.
     */
    private const int DEFAULT_TIMEOUT_SECONDS = 10;

    public function __construct(
        private HttpFactory $http,
    ) {}

    /**
     * `GET /admin/connector/info` — ungated on the connector side, so we
     * forward WITHOUT a bearer token. The connector returns its self-
     * describing payload (id, version, capabilities, …) with no secrets.
     */
    public function info(Request $request, string $connectorId): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/connector/info', withToken: false);
    }

    /** `GET /admin/health` — operational view across all sources. */
    public function health(Request $request, string $connectorId): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/health');
    }

    /** `GET /admin/queue` — pending egress queue depth. */
    public function queue(Request $request, string $connectorId): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/queue');
    }

    /** `GET /admin/quarantine` — quarantined observations. */
    public function quarantine(Request $request, string $connectorId): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/quarantine');
    }

    /** `GET /admin/runs/stats` — aggregated run counts (per source × status × day). */
    public function runsStats(Request $request, string $connectorId): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/runs/stats');
    }

    /** `GET /admin/sources` — configured ingest/egress pipelines. */
    public function sources(Request $request, string $connectorId): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/sources');
    }

    /** `GET /admin/sources/{name}` — operational view of one source. */
    public function source(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/sources/'.rawurlencode($name));
    }

    /** `GET /admin/sources/{name}/logs` — tail of the source's log ring buffer. */
    public function sourceLogs(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/sources/'.rawurlencode($name).'/logs');
    }

    /** `GET /admin/runs` — run history across all sources, time-range filterable. */
    public function runs(Request $request, string $connectorId): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/runs');
    }

    /** `GET /admin/sources/{name}/runs` — run history scoped to one source. */
    public function sourceRuns(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/sources/'.rawurlencode($name).'/runs');
    }

    /** `GET /admin/runs/{id}` — a single run with its full log excerpt. */
    public function run(Request $request, string $connectorId, string $id): JsonResponse
    {
        return $this->forward($request, $connectorId, '/admin/runs/'.rawurlencode($id));
    }

    // ── CONN-2 writes (management-api-spec.md §1.2) ─────────────────────────
    // Unsafe verbs, so the host StaGate gates these `sta.write`. The JSON body
    // is forwarded to the connector's CONN-1 write API verbatim; the connector
    // validates it (422 on a bad config) and rewrites its YAML atomically.

    /** `POST /admin/sources` — create a new source. Body: CreateSourceRequest. */
    public function createSource(Request $request, string $connectorId): JsonResponse
    {
        return $this->forwardWrite($request, $connectorId, '/admin/sources', 'post');
    }

    /** `PUT /admin/sources/{name}` — replace a source's full config. */
    public function replaceSource(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forwardWrite($request, $connectorId, '/admin/sources/'.rawurlencode($name), 'put');
    }

    /** `PATCH /admin/sources/{name}` — partial update (enable, schedule, …). */
    public function patchSource(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forwardWrite($request, $connectorId, '/admin/sources/'.rawurlencode($name), 'patch');
    }

    /** `DELETE /admin/sources/{name}` — remove a source. */
    public function deleteSource(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forwardWrite($request, $connectorId, '/admin/sources/'.rawurlencode($name), 'delete');
    }

    /** `POST /admin/sources/{name}:start` — lifecycle: bring the source up. */
    public function startSource(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forwardWrite($request, $connectorId, '/admin/sources/'.rawurlencode($name).':start', 'post');
    }

    /** `POST /admin/sources/{name}:stop` — lifecycle: drain and stop. */
    public function stopSource(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forwardWrite($request, $connectorId, '/admin/sources/'.rawurlencode($name).':stop', 'post');
    }

    /** `POST /admin/sources/{name}:test-run` — one pipeline cycle, no watermark. */
    public function testRunSource(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forwardWrite($request, $connectorId, '/admin/sources/'.rawurlencode($name).':test-run', 'post');
    }

    /** `POST /admin/sources/{name}:resync` — force flush + restart from cursor. */
    public function resyncSource(Request $request, string $connectorId, string $name): JsonResponse
    {
        return $this->forwardWrite($request, $connectorId, '/admin/sources/'.rawurlencode($name).':resync', 'post');
    }

    /**
     * Resolve the connector, forward the read to its `/admin/*` path and
     * relay the response. The inbound query string is passed through
     * transparently. On an upstream 408 the request is retried exactly once
     * (the connector returns 408 for a test-run timeout; a transient stall on
     * a read deserves one more attempt before we surface the failure).
     *
     * @param string $path Connector-side path beginning with `/admin/`.
     * @param bool $withToken Whether to inject the bearer token. `false` only
     *                        for the ungated `/admin/connector/info` route.
     */
    private function forward(
        Request $request,
        string $connectorId,
        string $path,
        bool $withToken = true,
    ): JsonResponse {
        $connector = $this->resolveConnector($connectorId);

        $pendingHeaders = [
            'Accept' => 'application/json',
        ];

        if ($withToken) {
            $token = $connector['admin_token'];
            if ($token === null) {
                // reason: a gated /admin route needs a bearer. Without a token
                // we cannot authenticate upstream, so fail fast with a
                // connector-level error rather than letting the connector
                // answer 401.
                throw ConnectorProxyException::missingToken($connectorId);
            }

            $pendingHeaders['Authorization'] = 'Bearer '.$token;
        }

        $url = $connector['base_url'].$path;
        /** @var array<string, mixed> $query */
        $query = $request->query();

        $response = $this->sendWithRetry(
            $connectorId,
            $connector['default_timeout'],
            $pendingHeaders,
            $url,
            $query,
        );

        // Relay the connector's response verbatim — its body and status. A
        // non-2xx (e.g. 404 source_not_found, 401 bad token) is forwarded
        // unchanged so the portal sees the connector's own error envelope and
        // can tell, from the upstream status, that it is a connector-level
        // response rather than a transport failure (which raises STA-502).
        return $this->relay($response);
    }

    /**
     * Forward a write (POST/PUT/PATCH/DELETE) to the connector's gated
     * `/admin/*` write API, relaying its response verbatim. Unlike {@see
     * forward} there is NO retry — write verbs are not safe to replay, so a
     * transport failure surfaces as STA-502 and the caller decides whether to
     * retry. The inbound JSON body is passed through unchanged; the connector
     * owns validation (a malformed config comes back as the connector's own
     * 422 envelope, relayed unmodified).
     *
     * @param string $path Connector-side path beginning with `/admin/`.
     * @param string $method One of `post`, `put`, `patch`, `delete`.
     */
    private function forwardWrite(
        Request $request,
        string $connectorId,
        string $path,
        string $method,
    ): JsonResponse {
        $connector = $this->resolveConnector($connectorId);

        $token = $connector['admin_token'];
        if ($token === null) {
            // A gated /admin write needs a bearer; fail fast rather than let
            // the connector answer 401 (mirrors {@see forward}).
            throw ConnectorProxyException::missingToken($connectorId);
        }

        $headers = [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$token,
        ];
        $url = $connector['base_url'].$path;
        /** @var array<string, mixed> $body */
        $body = $request->json()->all();

        try {
            $pending = $this->http->withHeaders($headers)->timeout($connector['default_timeout']);
            $response = match ($method) {
                'post' => $pending->post($url, $body),
                'put' => $pending->put($url, $body),
                'patch' => $pending->patch($url, $body),
                'delete' => $pending->delete($url, $body),
                default => throw new InvalidArgumentException("unsupported write method {$method}"),
            };
        } catch (ConnectionException $e) {
            throw ConnectorProxyException::transport($connectorId, $e);
        }

        return $this->relay($response);
    }

    /**
     * Issue the upstream GET with a single retry on a 408 response. A
     * transport failure (unreachable connector) raises ConnectionException,
     * which we translate into the STA-502-CONNECTOR transport envelope.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     */
    private function sendWithRetry(
        string $connectorId,
        int $timeout,
        array $headers,
        string $url,
        array $query,
    ): ClientResponse {
        try {
            $response = $this->http
                ->withHeaders($headers)
                ->timeout($timeout)
                ->get($url, $query);

            if ($response->status() === 408) {
                // reason: the connector returns 408 for a cycle that didn't
                // finish in time. A read that hit a transient stall is worth
                // exactly one more attempt before we surface the failure.
                $response = $this->http
                    ->withHeaders($headers)
                    ->timeout($timeout)
                    ->get($url, $query);
            }

            return $response;
        } catch (ConnectionException $e) {
            throw ConnectorProxyException::transport($connectorId, $e);
        }
    }

    /**
     * Relay the connector's response: its JSON body unchanged, its status,
     * and a JSON content-type. The admin token is request-only and never
     * present in the body, so nothing here can leak it.
     */
    private function relay(ClientResponse $response): JsonResponse
    {
        $body = $response->json();

        return new JsonResponse(
            data: $body,
            status: $response->status(),
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * Look up a connector's config block by id. An unknown id — or one whose
     * `base_url` is not configured — is a 404: from the portal's perspective
     * the connector simply is not available through this server.
     *
     * @return array{base_url: string, admin_token: ?string, default_timeout: int}
     */
    private function resolveConnector(string $connectorId): array
    {
        $block = config('sensorthings.connectors.'.$connectorId);

        if (! is_array($block)) {
            throw NotFoundException::forConnector($connectorId);
        }

        $baseUrl = $block['base_url'] ?? null;
        if (! is_string($baseUrl) || $baseUrl === '') {
            throw NotFoundException::forConnector($connectorId);
        }

        $token = $block['admin_token'] ?? null;
        $timeout = $block['default_timeout'] ?? null;

        return [
            'base_url' => rtrim($baseUrl, '/'),
            'admin_token' => is_string($token) && $token !== '' ? $token : null,
            'default_timeout' => is_int($timeout) && $timeout > 0 ? $timeout : self::DEFAULT_TIMEOUT_SECONDS,
        ];
    }
}
