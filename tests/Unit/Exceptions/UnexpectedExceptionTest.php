<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\StaException;
use Collaborall\TestbedSensordataServer\Exceptions\StaExceptionRenderer;
use Collaborall\TestbedSensordataServer\Exceptions\UnexpectedException;

it('produces a generic message when debug is off', function (): void {
    $previous = new RuntimeException('connection refused');

    $exception = UnexpectedException::fromThrowable($previous, debug: false);

    expect($exception)->toBeInstanceOf(StaException::class);
    expect($exception->errorCode())->toBe('STA-500-UNEXPECTED');
    expect($exception->httpStatus())->toBe(500);
    expect($exception->target())->toBeNull();
    expect($exception->getMessage())->toBe('An unexpected server error occurred.');
    expect($exception->getPrevious())->toBe($previous);
});

it('embeds the triggering class, message and file:line when debug is on', function (): void {
    $previous = new RuntimeException('database is down');

    $exception = UnexpectedException::fromThrowable($previous, debug: true);

    $message = $exception->getMessage();

    expect($message)->toContain('RuntimeException');
    expect($message)->toContain('database is down');
    expect($message)->toMatch('/\\(at .+:\\d+\\)$/');
    // Stack traces are deliberately omitted from the envelope — they
    // would leak internal paths and code structure to clients.
    expect($message)->not->toContain('Stack trace');
});

it('omits the target key in the rendered envelope', function (): void {
    $previous = new RuntimeException('boom');
    $exception = UnexpectedException::fromThrowable($previous, debug: false);

    $renderer = new StaExceptionRenderer;
    $response = $renderer->render($exception);

    expect($response->getStatusCode())->toBe(500);

    /** @var array<string, mixed> $body */
    $body = json_decode((string) $response->getContent(), true);

    expect($body)->toBe([
        'error' => [
            'code' => 'STA-500-UNEXPECTED',
            'message' => 'An unexpected server error occurred.',
        ],
    ]);
});
