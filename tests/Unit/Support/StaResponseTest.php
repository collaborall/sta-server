<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\Support\StaResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\AssertionFailedError;

/**
 * STA-021 - shape-assertion contract of the typed JSON helper. Every
 * accessor must (a) return the right primitive type on a well-formed
 * envelope and (b) fail with a descriptive PHPUnit assertion error on
 * a malformed envelope - never silently return null or string-cast a
 * numeric.
 *
 * @return TestResponse<JsonResponse>
 */
function staResponseFromArray(mixed $payload): TestResponse
{
    return new TestResponse(new JsonResponse($payload));
}

it('returns the decoded body as a string-keyed array', function (): void {
    $payload = ['@iot.id' => 1, 'name' => 'Pump-A'];
    $sta = new StaResponse(staResponseFromArray($payload));

    expect($sta->body())->toBe($payload);
});

it('fails with a descriptive assertion when the body is not an array', function (): void {
    $sta = new StaResponse(staResponseFromArray('not an array'));

    expect(static fn (): array => $sta->body())
        ->toThrow(AssertionFailedError::class, 'Expected the response body to be a JSON object');
});

it('iotId returns an int on a well-formed entity envelope', function (): void {
    $sta = new StaResponse(staResponseFromArray(['@iot.id' => 42, 'name' => 'x']));

    expect($sta->iotId())->toBeInt()->toBe(42);
});

it('iotId fails when @iot.id is missing', function (): void {
    $sta = new StaResponse(staResponseFromArray(['name' => 'x']));

    expect(static fn (): int => $sta->iotId())
        ->toThrow(AssertionFailedError::class, '@iot.id');
});

it('iotId fails when @iot.id is not an integer', function (): void {
    $sta = new StaResponse(staResponseFromArray(['@iot.id' => '42']));

    expect(static fn (): int => $sta->iotId())
        ->toThrow(AssertionFailedError::class, 'must be an integer');
});

it('iotSelfLink returns a string', function (): void {
    $sta = new StaResponse(staResponseFromArray([
        '@iot.id' => 1,
        '@iot.selfLink' => 'http://localhost/v1.1/Things(1)',
    ]));

    expect($sta->iotSelfLink())
        ->toBeString()
        ->toBe('http://localhost/v1.1/Things(1)');
});

it('iotCount returns an int', function (): void {
    $sta = new StaResponse(staResponseFromArray(['@iot.count' => 7, 'value' => []]));

    expect($sta->iotCount())->toBeInt()->toBe(7);
});

it('iotNextLink returns null when absent and string when present', function (): void {
    $without = new StaResponse(staResponseFromArray(['@iot.count' => 0, 'value' => []]));
    expect($without->iotNextLink())->toBeNull();

    $with = new StaResponse(staResponseFromArray([
        '@iot.count' => 100,
        'value' => [],
        '@iot.nextLink' => 'http://localhost/v1.1/Things?$skip=2&$top=2',
    ]));
    expect($with->iotNextLink())
        ->toBeString()
        ->toBe('http://localhost/v1.1/Things?$skip=2&$top=2');
});

it('value returns a list of string-keyed arrays', function (): void {
    $sta = new StaResponse(staResponseFromArray([
        '@iot.count' => 2,
        'value' => [
            ['@iot.id' => 1, 'name' => 'A'],
            ['@iot.id' => 2, 'name' => 'B'],
        ],
    ]));

    $value = $sta->value();
    expect($value)
        ->toBeArray()
        ->toHaveCount(2);
    expect($value[0])->toBe(['@iot.id' => 1, 'name' => 'A']);
    expect($value[1])->toBe(['@iot.id' => 2, 'name' => 'B']);
});

it('value fails when value is missing', function (): void {
    $sta = new StaResponse(staResponseFromArray(['@iot.count' => 0]));

    expect(static fn (): array => $sta->value())
        ->toThrow(AssertionFailedError::class, 'missing the OGC `value` key');
});

it('value fails when an item is not an object', function (): void {
    $sta = new StaResponse(staResponseFromArray([
        '@iot.count' => 1,
        'value' => ['not-an-object'],
    ]));

    expect(static fn (): array => $sta->value())
        ->toThrow(AssertionFailedError::class, 'must be a JSON object');
});

it('errorCode and errorTarget unwrap the OGC error envelope', function (): void {
    $sta = new StaResponse(staResponseFromArray([
        'error' => [
            'code' => 'STA-404',
            'target' => 'Things(999999)',
            'message' => 'Entity not found.',
        ],
    ]));

    expect($sta->errorCode())->toBe('STA-404');
    expect($sta->errorTarget())->toBe('Things(999999)');
    expect($sta->errorMessage())->toBe('Entity not found.');
});

it('errorCode fails when the error envelope is absent', function (): void {
    $sta = new StaResponse(staResponseFromArray(['something' => 'else']));

    expect(static fn (): string => $sta->errorCode())
        ->toThrow(AssertionFailedError::class, 'missing the OGC `error` envelope');
});

it('errorHasTarget reports presence and absence of the target key', function (): void {
    $withTarget = new StaResponse(staResponseFromArray([
        'error' => [
            'code' => 'STA-404',
            'message' => 'Entity not found.',
            'target' => 'Things(999999)',
        ],
    ]));
    $withoutTarget = new StaResponse(staResponseFromArray([
        'error' => [
            'code' => 'STA-500-UNEXPECTED',
            'message' => 'An unexpected server error occurred.',
        ],
    ]));

    expect($withTarget->errorHasTarget())->toBeTrue();
    expect($withoutTarget->errorHasTarget())->toBeFalse();
});

it('errorHasTarget fails when the error envelope is absent', function (): void {
    $sta = new StaResponse(staResponseFromArray(['something' => 'else']));

    expect(static fn (): bool => $sta->errorHasTarget())
        ->toThrow(AssertionFailedError::class, 'missing the OGC `error` envelope');
});
