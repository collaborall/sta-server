<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\User;
use Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Exceptions\StaException;
use Collaborall\TestbedSensordataServer\Exceptions\ValidationException;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

/**
 * Sanctum-backed authentication endpoints for the portal.
 *
 * Each sta-server instance owns its own user pool. The portal stores a
 * bearer token per server and authenticates against this controller to
 * mint additional scoped tokens. See docs/management-api-spec.md (auth
 * extension) and the multi-server portal blueprint for context.
 *
 * Endpoints (mounted under `/v1.1/auth/...` by routes/sta.php):
 *
 *   POST   /auth/login          public  — exchange email + password for a bootstrap token
 *   POST   /auth/logout         auth    — revoke the current request's token
 *   GET    /auth/me             auth    — current user + token abilities
 *   GET    /auth/tokens         auth    — list own tokens (metadata only, never the plaintext)
 *   POST   /auth/tokens         auth    — mint a scoped token (plaintext returned once)
 *   DELETE /auth/tokens/{id}    auth    — revoke a specific token
 *
 * Abilities are validated against the `sensorthings.auth.allowed_abilities`
 * whitelist; unknown values yield 422 via the OGC error envelope.
 */
final class AuthController
{
    public function login(Request $request): JsonResponse
    {
        $email = $request->input('email');
        $password = $request->input('password');

        if (! is_string($email) || $email === '') {
            throw ValidationException::forField('email', 'The email field is required.');
        }
        if (! is_string($password) || $password === '') {
            throw ValidationException::forField('password', 'The password field is required.');
        }

        $user = User::query()->where('email', $email)->first();
        if (! $user instanceof User || ! Auth::guard('web')->validate(['email' => $email, 'password' => $password])) {
            // reason: surface a generic 401-equivalent through the OGC
            // envelope without disclosing whether the email exists.
            throw new class('Invalid credentials.') extends StaException
            {
                public function __construct(string $message)
                {
                    parent::__construct(
                        message: $message,
                        errorCode: 'STA-401',
                        httpStatus: 401,
                    );
                }
            };
        }

        $abilities = $this->defaultAbilities();
        $name = 'bootstrap-'.new DateTimeImmutable('now', new DateTimeZone('UTC'))->format('YmdHis');

        $token = $user->createToken($name, $abilities);

        return new JsonResponse([
            'user' => [
                'id' => $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
            ],
            'token' => $token->plainTextToken,
            'abilities' => $abilities,
        ], 200);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return new JsonResponse(['status' => 'ok'], 200);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);
        $token = $user->currentAccessToken();

        $abilities = $token instanceof PersonalAccessToken
            ? $this->normaliseAbilities($token->abilities)
            : [];

        return new JsonResponse([
            'user' => [
                'id' => $user->getKey(),
                'name' => $user->name,
                'email' => $user->email,
            ],
            'token' => [
                'name' => $token instanceof PersonalAccessToken ? $token->name : null,
                'abilities' => $abilities,
                'last_used_at' => $token instanceof PersonalAccessToken
                    ? $this->formatTimestamp($token->last_used_at)
                    : null,
                'expires_at' => $token instanceof PersonalAccessToken
                    ? $this->formatTimestamp($token->expires_at)
                    : null,
            ],
        ], 200);
    }

    public function listTokens(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);

        /** @var Collection<int, PersonalAccessToken> $tokens */
        $tokens = $user->tokens()->orderBy('id', 'desc')->get();

        $data = $tokens->map(fn (PersonalAccessToken $t): array => [
            'id' => $t->getKey(),
            'name' => $t->name,
            'abilities' => $this->normaliseAbilities($t->abilities),
            'last_used_at' => $this->formatTimestamp($t->last_used_at),
            'expires_at' => $this->formatTimestamp($t->expires_at),
            'created_at' => $this->formatTimestamp($t->created_at),
        ])->all();

        return new JsonResponse(['data' => $data], 200);
    }

    public function createToken(Request $request): JsonResponse
    {
        $user = $this->requireUser($request);

        $currentToken = $user->currentAccessToken();
        $currentAbilities = $currentToken instanceof PersonalAccessToken
            ? $this->normaliseAbilities($currentToken->abilities)
            : [];

        // reason: only callers holding the `tokens.write` ability (or a
        // wildcard `*` granted by sta:install --print-token) may mint new
        // tokens. Mirrors the explicit ability scoping documented in the
        // portal blueprint.
        if (! in_array('*', $currentAbilities, true)
            && ! in_array('tokens.write', $currentAbilities, true)
        ) {
            throw ForbiddenException::forGate('tokens.write');
        }

        $name = $request->input('name');
        $rawAbilities = $request->input('abilities');
        $expiresAtInput = $request->input('expires_at');

        if (! is_string($name) || $name === '') {
            throw ValidationException::forField('name', 'The name field is required.');
        }
        if (! is_array($rawAbilities) || $rawAbilities === []) {
            throw ValidationException::forField('abilities', 'The abilities field must be a non-empty array.');
        }

        $abilities = $this->validateAbilities($rawAbilities);

        $expiresAt = null;
        if ($expiresAtInput !== null) {
            if (! is_string($expiresAtInput) || $expiresAtInput === '') {
                throw ValidationException::forField('expires_at', 'The expires_at field must be an ISO-8601 timestamp.');
            }
            try {
                $expiresAt = new DateTimeImmutable($expiresAtInput);
            } catch (Throwable $e) {
                throw ValidationException::forField('expires_at', 'The expires_at field must be a valid ISO-8601 timestamp.', $e);
            }
        }

        $token = $user->createToken($name, $abilities, $expiresAt);

        /** @var PersonalAccessToken $accessToken */
        $accessToken = $token->accessToken;

        return new JsonResponse([
            'id' => $accessToken->getKey(),
            'name' => $accessToken->name,
            'abilities' => $abilities,
            'expires_at' => $this->formatTimestamp($accessToken->expires_at),
            'token' => $token->plainTextToken,
        ], 201);
    }

    public function revokeToken(Request $request, string $id): JsonResponse
    {
        $user = $this->requireUser($request);

        if (! ctype_digit($id)) {
            throw ValidationException::forField('id', 'The token id must be a positive integer.');
        }

        /** @var PersonalAccessToken|null $token */
        $token = $user->tokens()->whereKey((int) $id)->first();
        if (! $token instanceof PersonalAccessToken) {
            throw NotFoundException::forEntity('PersonalAccessToken', (int) $id);
        }

        $token->delete();

        return new JsonResponse(['status' => 'ok'], 200);
    }

    private function requireUser(Request $request): User
    {
        /** @var Authenticatable|null $user */
        $user = $request->user();
        if (! $user instanceof User) {
            throw ForbiddenException::forGate('auth');
        }

        return $user;
    }

    /**
     * @param array<int|string, mixed> $input
     * @return list<string>
     */
    private function validateAbilities(array $input): array
    {
        $allowed = $this->allowedAbilities();
        $clean = [];
        foreach ($input as $entry) {
            if (! is_string($entry) || $entry === '') {
                throw ValidationException::forField('abilities', 'Abilities must be non-empty strings.');
            }
            if (! in_array($entry, $allowed, true)) {
                throw ValidationException::forField('abilities', "Ability '{$entry}' is not allowed.");
            }
            if (! in_array($entry, $clean, true)) {
                $clean[] = $entry;
            }
        }
        if ($clean === []) {
            throw ValidationException::forField('abilities', 'At least one ability is required.');
        }

        return $clean;
    }

    /**
     * @return list<string>
     */
    private function allowedAbilities(): array
    {
        $configured = config('sensorthings.auth.allowed_abilities', [
            'sta.read', 'sta.write', 'secrets.read', 'secrets.write', 'tasks.write', 'tokens.write',
        ]);
        if (! is_array($configured)) {
            return ['sta.read', 'sta.write'];
        }
        $out = [];
        foreach ($configured as $entry) {
            if (is_string($entry) && $entry !== '') {
                $out[] = $entry;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function defaultAbilities(): array
    {
        $configured = config('sensorthings.auth.default_abilities', ['sta.read', 'sta.write']);
        if (! is_array($configured)) {
            return ['sta.read', 'sta.write'];
        }
        $out = [];
        foreach ($configured as $entry) {
            if (is_string($entry) && $entry !== '') {
                $out[] = $entry;
            }
        }

        return $out === [] ? ['sta.read', 'sta.write'] : $out;
    }

    /**
     * Sanctum stores abilities as a JSON string under the `abilities` cast.
     * Defensive: cope with already-decoded arrays and with malformed values.
     *
     * @return list<string>
     */
    private function normaliseAbilities(mixed $value): array
    {
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            $value = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $entry) {
            if (is_string($entry) && $entry !== '') {
                $out[] = $entry;
            }
        }

        return $out;
    }

    private function formatTimestamp(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format(DateTimeInterface::ATOM);
        }

        return null;
    }
}
