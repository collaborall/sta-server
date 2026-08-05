<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Collaborall\TestbedSensordataServer\Exceptions\StaExceptionRenderer;

it('builds an STA-403 envelope from a gate ability name', function (): void {
    $exception = ForbiddenException::forGate('sta.write');

    expect($exception->errorCode())->toBe('STA-403');
    expect($exception->httpStatus())->toBe(403);
    expect($exception->target())->toBe('sta.write');
    expect($exception->getMessage())->toBe('Forbidden: missing ability sta.write.');
});

it('preserves the previous throwable for chained exceptions', function (): void {
    $previous = new RuntimeException('upstream gate failure');

    $exception = ForbiddenException::forGate('sta.read', $previous);

    expect($exception->getPrevious())->toBe($previous);
});

it('renders through the OGC envelope with code, message and target', function (): void {
    $renderer = new StaExceptionRenderer;
    $exception = ForbiddenException::forGate('sta.write');

    $response = $renderer->render($exception);

    expect($response->getStatusCode())->toBe(403);
    expect($response->headers->get('Content-Type'))->toBe('application/json;charset=UTF-8');

    $body = json_decode((string) $response->getContent(), true);

    expect($body)->toBe([
        'error' => [
            'code' => 'STA-403',
            'message' => 'Forbidden: missing ability sta.write.',
            'target' => 'sta.write',
        ],
    ]);
});
