<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Services\ServerConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Live server-config endpoint for the management portal's Config-tab.
 *
 * Implements §9 of `docs/management-api-spec.md`. Two routes:
 *
 *   GET  /v1.1/config — snake_case mirror of the effective config (sta.read)
 *   POST /v1.1/config — sparse patch of the runtime-editable subset (sta.write)
 *
 * The GET shape is contract-pinned against the portal's
 * `src/config/serverConfigSchemas.ts` normaliser: file defaults from
 * `config/sensorthings.php` with any persisted runtime overrides layered on
 * top, so an operator's last save is reflected immediately on the next read
 * without a server restart.
 *
 * Gate enforcement lives in the host integration's `StaGate` middleware —
 * `sta.read` for GET, `sta.write` for POST. Neither route is on the gate's
 * `BYPASS_ROUTES` list (only `/health` is), so a caller without the matching
 * ability gets a 403 via the OGC error envelope, exactly like `/stats` and
 * the conformance routes. The route names are `sensorthings.config.show` and
 * `sensorthings.config.update`.
 *
 * The controller stays thin: it shells the request body to
 * {@see ServerConfigService} which owns validation, clamping, immutable-key
 * rejection and persistence. Out-of-range scalars are clamped (not rejected);
 * unknown or deploy-time keys raise a 400 OGC envelope.
 */
final readonly class ServerConfigController
{
    public function __construct(
        private ServerConfigService $service,
    ) {}

    /**
     * `GET /v1.1/config` — effective config snapshot. Gated `sta.read`.
     */
    public function show(): JsonResponse
    {
        return new JsonResponse(
            data: $this->service->effective(),
            status: Response::HTTP_OK,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * `POST /v1.1/config` — sparse patch of the editable subset. Gated
     * `sta.write`. Returns the freshly-applied effective snapshot so the portal
     * can honour any backend-applied clamping without a second round-trip.
     */
    public function update(Request $request): JsonResponse
    {
        $patch = $request->json()->all();

        if (! is_array($patch)) {
            throw BadRequestException::invalidQuery(
                'Request body must be a JSON object matching the config shape.',
                target: 'body',
            );
        }

        /** @var array<string, mixed> $patch */
        $applied = $this->service->applyPatch($patch);

        return new JsonResponse(
            data: $applied,
            status: Response::HTTP_OK,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
