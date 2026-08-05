<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Translates StaException instances into the OGC error envelope defined in
 * OGC-COMPLIANCE.md.
 *
 * The envelope is:
 *
 *   { "error": { "code": "STA-400", "message": "...", "target": "$filter" } }
 *
 * No stack traces, no Laravel-flavoured 'errors' object. Production callers
 * must see only the spec-shaped payload.
 */
final class StaExceptionRenderer
{
    public function render(StaException $exception): JsonResponse
    {
        $payload = [
            'error' => array_filter([
                'code' => $exception->errorCode(),
                'message' => $exception->getMessage(),
                'target' => $exception->target(),
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
        ];

        return new JsonResponse(
            data: $payload,
            status: $exception->httpStatus(),
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /**
     * Render a framework `HttpExceptionInterface` (404 route miss, 405 wrong
     * verb, 401 unauthenticated, …) through the same OGC envelope so clients
     * of `/v1.1` never see Laravel's default `{"message": ...}` shape for the
     * routing/framework-level errors that never reach a package exception.
     *
     * The error code follows the package convention `STA-{status}`; the
     * message reuses the framework message when present, otherwise a status-
     * derived default.
     */
    public function renderHttpException(HttpExceptionInterface $exception): JsonResponse
    {
        $status = $exception->getStatusCode();
        $message = $exception->getMessage();
        if ($message === '') {
            $message = HttpResponse::$statusTexts[$status] ?? 'HTTP error';
        }

        $payload = [
            'error' => [
                'code' => 'STA-'.$status,
                'message' => $message,
            ],
        ];

        return new JsonResponse(
            data: $payload,
            status: $status,
            headers: ['Content-Type' => 'application/json;charset=UTF-8'],
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
