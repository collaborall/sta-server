<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\ValidationException;
use Illuminate\Validation\ValidationException as LaravelValidationException;

it('builds an STA-422 envelope from a single field name', function (): void {
    $exception = ValidationException::forField('properties', 'Must be a JSON object.');

    expect($exception->errorCode())->toBe('STA-422');
    expect($exception->httpStatus())->toBe(422);
    expect($exception->target())->toBe('properties');
    expect($exception->getMessage())->toBe('Must be a JSON object.');
});

it('extracts the first failing field from a Laravel ValidationException', function (): void {
    /** @var LaravelValidationException $laravel */
    $laravel = LaravelValidationException::withMessages([
        'name' => ['The name field is required.'],
        'description' => ['The description must be a string.'],
    ]);

    $sta = ValidationException::fromLaravel($laravel);

    expect($sta->errorCode())->toBe('STA-422');
    expect($sta->httpStatus())->toBe(422);
    expect($sta->target())->toBe('name');
    expect($sta->getMessage())->toBe('The name field is required.');
});
