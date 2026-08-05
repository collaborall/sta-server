<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\PersonalAccessToken;
use Collaborall\TestbedSensordataServer\Entities\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\SanctumServiceProvider;

/*
 * RQ3 portal auth — Sanctum login + token CRUD (AuthController). The package
 * does not bind its own auth guard, so the test wires the `web`/`sanctum`
 * guards onto the package User model the way a host application would.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE users, personal_access_tokens RESTART IDENTITY CASCADE');

    config([
        'sensorthings.links.base_url' => 'http://localhost/v1.1',
        'auth.providers.users.model' => User::class,
        'auth.guards.sanctum' => ['driver' => 'sanctum', 'provider' => 'users'],
    ]);

    // The package leaves auth wiring to the host; register Sanctum's guard
    // driver so the `auth:sanctum` routes resolve in the Testbench app.
    app()->register(SanctumServiceProvider::class);
});

function aUser(): User
{
    return User::query()->create([
        'name' => 'Pilot',
        'email' => 'pilot@example.org',
        'password' => 'correct-horse',
    ]);
}

/**
 * @param list<string> $abilities
 */
function bearer(User $user, array $abilities): string
{
    return $user->createToken('seed', $abilities)->plainTextToken;
}

it('logs in with valid credentials and returns a scoped token', function (): void {
    aUser();

    $response = $this->postJson('/v1.1/auth/login', [
        'email' => 'pilot@example.org',
        'password' => 'correct-horse',
    ]);

    $response->assertOk();
    $response->assertJsonPath('user.email', 'pilot@example.org');
    $response->assertJsonPath('abilities', ['sta.read', 'sta.write']);
    expect(sta($response)->body())->toHaveKey('token');
})->group('integration');

it('rejects a wrong password with STA-401', function (): void {
    aUser();

    $response = $this->postJson('/v1.1/auth/login', [
        'email' => 'pilot@example.org',
        'password' => 'wrong',
    ]);

    $response->assertStatus(401);
    expect(sta($response)->errorCode())->toBe('STA-401');
})->group('integration');

it('rejects a login missing the email field with STA-422', function (): void {
    $response = $this->postJson('/v1.1/auth/login', ['password' => 'x']);

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
})->group('integration');

it('returns the authenticated user and token metadata from /auth/me', function (): void {
    $user = aUser();
    $token = bearer($user, ['sta.read']);

    $response = $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/v1.1/auth/me');

    $response->assertOk();
    $response->assertJsonPath('user.email', 'pilot@example.org');
    $response->assertJsonPath('token.abilities', ['sta.read']);
})->group('integration');

it('lists the caller’s own tokens', function (): void {
    $user = aUser();
    $token = bearer($user, ['sta.read']);

    $response = $this->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/v1.1/auth/tokens');

    $response->assertOk();
    expect($response->json('data'))->toHaveCount(1);
})->group('integration');

it('mints a new token when the caller holds tokens.write', function (): void {
    $user = aUser();
    $token = bearer($user, ['tokens.write']);

    $response = $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/v1.1/auth/tokens', [
            'name' => 'ci-runner',
            'abilities' => ['sta.read'],
        ]);

    $response->assertStatus(201);
    $response->assertJsonPath('name', 'ci-runner');
    $response->assertJsonPath('abilities', ['sta.read']);
    expect(sta($response)->body())->toHaveKey('token');
})->group('integration');

it('forbids minting a token without the tokens.write ability', function (): void {
    $user = aUser();
    $token = bearer($user, ['sta.read']);

    $response = $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/v1.1/auth/tokens', [
            'name' => 'nope',
            'abilities' => ['sta.read'],
        ]);

    $response->assertStatus(403);
    expect(sta($response)->errorCode())->toBe('STA-403');
})->group('integration');

it('rejects minting a token with an ability outside the allowlist', function (): void {
    $user = aUser();
    $token = bearer($user, ['tokens.write']);

    $response = $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/v1.1/auth/tokens', [
            'name' => 'bad',
            'abilities' => ['root.everything'],
        ]);

    $response->assertStatus(422);
})->group('integration');

it('revokes a specific token by id', function (): void {
    $user = aUser();
    $admin = bearer($user, ['tokens.write']);
    /** @var PersonalAccessToken $victimToken */
    $victimToken = $user->createToken('victim', ['sta.read'])->accessToken;
    $victimId = $victimToken->id;

    $response = $this->withHeader('Authorization', 'Bearer '.$admin)
        ->deleteJson('/v1.1/auth/tokens/'.$victimId);

    $response->assertOk();
})->group('integration');

it('logs out by revoking the current token', function (): void {
    $user = aUser();
    $token = bearer($user, ['sta.read']);

    expect(PersonalAccessToken::query()->count())->toBe(1);

    $response = $this->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/v1.1/auth/logout');

    $response->assertOk();

    // The current token row must be revoked (deleted) by logout.
    expect(PersonalAccessToken::query()->count())->toBe(0);
})->group('integration');
