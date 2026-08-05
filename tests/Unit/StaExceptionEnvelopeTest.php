<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\BadRequestException;
use Collaborall\TestbedSensordataServer\Exceptions\StaExceptionRenderer;

it('renders the OGC error envelope shape', function (): void {
    $renderer = new StaExceptionRenderer;
    $exception = BadRequestException::invalidQuery(
        'Invalid $filter syntax: unexpected token at position 12',
        target: '$filter',
    );

    $response = $renderer->render($exception);

    expect($response->getStatusCode())->toBe(400);
    expect($response->headers->get('Content-Type'))->toBe('application/json;charset=UTF-8');

    $body = json_decode((string) $response->getContent(), true);

    expect($body)->toBe([
        'error' => [
            'code' => 'STA-400',
            'message' => 'Invalid $filter syntax: unexpected token at position 12',
            'target' => '$filter',
        ],
    ]);
});

it('omits the target key when none is supplied', function (): void {
    $renderer = new StaExceptionRenderer;
    $exception = BadRequestException::invalidQuery('Generic 400');

    $response = $renderer->render($exception);
    $body = json_decode((string) $response->getContent(), true);

    expect($body['error'])->not->toHaveKey('target');
});
