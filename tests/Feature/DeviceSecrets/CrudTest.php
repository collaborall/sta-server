<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Entities\DeviceSecret;
use Collaborall\TestbedSensordataServer\Tests\Factories\ThingFactory;
use Illuminate\Support\Facades\DB;

/*
 * RQ3 §1.6/§1.8 — DeviceSecret vault CRUD. The ciphertext (`value_encrypted`)
 * is hidden by default and only surfaced with `?include=ciphertext`.
 * Exercises DeviceSecretController + DeviceSecretResource + the entity.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE device_secrets, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function secretPayload(int $thingId, array $overrides = []): array
{
    return array_merge([
        'thingId' => $thingId,
        'name' => 'broker-password',
        'type' => 'password',
        'valueEncrypted' => 'BASE64CIPHERTEXT==',
        'pubkeyFingerprint' => 'SHA256:abcdef',
    ], $overrides);
}

it('creates a DeviceSecret and hides the ciphertext by default', function (): void {
    $thing = ThingFactory::create(['type' => 'device']);

    $response = $this->postJson('/v1.1/DeviceSecrets', secretPayload($thing->id));

    $response->assertStatus(201);
    $body = sta($response)->body();

    expect($body['name'])->toBe('broker-password');
    expect($body['thingId'])->toBe($thing->id);
    expect($body)->not->toHaveKey('valueEncrypted');

    $id = sta($response)->iotId();
    $response->assertHeader('Location', 'http://localhost/v1.1/DeviceSecrets('.$id.')');
})->group('integration');

it('rejects a DeviceSecret referencing a missing Thing with STA-422', function (): void {
    $response = $this->postJson('/v1.1/DeviceSecrets', secretPayload(999999));

    $response->assertStatus(422);
    expect(sta($response)->errorCode())->toBe('STA-422');
})->group('integration');

it('surfaces the ciphertext only with ?include=ciphertext', function (): void {
    $thing = ThingFactory::create(['type' => 'device']);
    $secret = DeviceSecret::query()->create([
        'thing_id' => $thing->id,
        'name' => 'broker-password',
        'type' => 'password',
        'value_encrypted' => 'BASE64CIPHERTEXT==',
        'pubkey_fingerprint' => 'SHA256:abcdef',
    ]);

    $hidden = $this->getJson('/v1.1/DeviceSecrets('.$secret->id.')');
    expect(sta($hidden)->body())->not->toHaveKey('valueEncrypted');

    $shown = $this->getJson('/v1.1/DeviceSecrets('.$secret->id.')?include=ciphertext');
    expect(sta($shown)->body()['valueEncrypted'])->toBe('BASE64CIPHERTEXT==');
})->group('integration');

it('lists DeviceSecrets without ever leaking ciphertext', function (): void {
    $thing = ThingFactory::create(['type' => 'device']);
    DeviceSecret::query()->create([
        'thing_id' => $thing->id,
        'name' => 's1', 'type' => 'password',
        'value_encrypted' => 'X==', 'pubkey_fingerprint' => 'SHA256:a',
    ]);

    $response = $this->getJson('/v1.1/DeviceSecrets?include=ciphertext');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
    expect(sta($response)->value()[0])->not->toHaveKey('valueEncrypted');
})->group('integration');

it('PATCH updates a DeviceSecret and DELETE removes it', function (): void {
    $thing = ThingFactory::create(['type' => 'device']);
    $secret = DeviceSecret::query()->create([
        'thing_id' => $thing->id,
        'name' => 'old', 'type' => 'password',
        'value_encrypted' => 'X==', 'pubkey_fingerprint' => 'SHA256:a',
    ]);
    $id = $secret->id;

    $patch = $this->patchJson('/v1.1/DeviceSecrets('.$id.')', ['name' => 'renamed']);
    $patch->assertOk();
    expect(sta($patch)->body()['name'])->toBe('renamed');

    $delete = $this->deleteJson('/v1.1/DeviceSecrets('.$id.')');
    $delete->assertOk();
    expect(DeviceSecret::query()->find($id))->toBeNull();
})->group('integration');

it('lists DeviceSecrets nested under a Thing', function (): void {
    $thing = ThingFactory::create(['type' => 'device']);
    DeviceSecret::query()->create([
        'thing_id' => $thing->id,
        'name' => 'nested', 'type' => 'password',
        'value_encrypted' => 'X==', 'pubkey_fingerprint' => 'SHA256:a',
    ]);

    $response = $this->getJson('/v1.1/Things('.$thing->id.')/DeviceSecrets');

    $response->assertOk();
    expect(sta($response)->iotCount())->toBe(1);
})->group('integration');
