<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Requests;

use Collaborall\TestbedSensordataServer\Exceptions\ValidationException as StaValidationException;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException as LaravelValidationException;
use Override;

/**
 * Package-internal base class for STA FormRequests.
 *
 * Re-emits Laravel's default `{message, errors}` validation shape as the OGC
 * error envelope (RULES.md R4.4). Every concrete FormRequest in the package
 * extends this class instead of Laravel's FormRequest so the spec-shaped
 * payload is guaranteed without a global exception-handler override.
 */
abstract class StaFormRequest extends FormRequest
{
    #[Override]
    protected function failedValidation(Validator $validator): never
    {
        $laravelException = new LaravelValidationException($validator);

        throw StaValidationException::fromLaravel($laravelException);
    }

    public function authorize(): bool
    {
        // Auth and ability checks are the host application's responsibility
        // (RULES.md R2.2, R2.3). The package never gates inside FormRequests.
        return true;
    }
}
