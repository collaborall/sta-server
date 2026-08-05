<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use Illuminate\Validation\ValidationException as LaravelValidationException;
use Throwable;

/**
 * HTTP 422 — request body failed validation.
 *
 * Maps to the OGC error envelope with code STA-422. The `target` field carries
 * the first offending property path (e.g. `name`) so the caller can locate
 * the failure without our package re-emitting Laravel's `{message, errors}`
 * shape (RULES.md R4.4).
 */
final class ValidationException extends StaException
{
    public static function forField(string $field, string $message, ?Throwable $previous = null): self
    {
        return new self(
            message: $message,
            errorCode: 'STA-422',
            httpStatus: 422,
            target: $field,
            previous: $previous,
        );
    }

    public static function fromLaravel(LaravelValidationException $previous): self
    {
        /** @var array<string, array<int, string>> $errors */
        $errors = $previous->errors();
        $firstField = array_key_first($errors);
        $firstField = is_string($firstField) ? $firstField : null;
        $firstMessage = $firstField !== null && isset($errors[$firstField][0])
            ? $errors[$firstField][0]
            : 'The request body failed validation.';

        return new self(
            message: $firstMessage,
            errorCode: 'STA-422',
            httpStatus: 422,
            target: $firstField,
            previous: $previous,
        );
    }
}
