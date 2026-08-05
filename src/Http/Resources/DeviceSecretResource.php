<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\DeviceSecret;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * Serialises a DeviceSecret into the RQ3 JSON shape — see
 * references/RQ3-SPEC.md §1.6.
 *
 * Reproduces the wire format previously emitted by
 * {@see ShapesRq3Entities::shapeDeviceSecret()},
 * but routes the `Thing` singleton navigation through
 * {@see EmitsExpandedRelations}.
 *
 * Security contract (SPEC §1.6): `valueEncrypted` is emitted only when the
 * caller explicitly opted in via {@see self::withCiphertext()} — `index()`
 * never carries it, `show()` carries it for `?include=ciphertext`. The
 * ciphertext is a raw base64 blob the server never decrypts.
 *
 * @property-read DeviceSecret $resource
 */
final class DeviceSecretResource extends JsonResource
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    private bool $includeCiphertext = false;

    /**
     * Fluent opt-in for the encrypted blob. Defaults to off so list and the
     * bare show shape stay free of ciphertext per SPEC §1.6.
     */
    public function withCiphertext(bool $include): static
    {
        $this->includeCiphertext = $include;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var DeviceSecret $secret */
        $secret = $this->resource;
        $links = app(IotLinkBuilder::class);
        $id = (int) $secret->id;

        $payload = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('DeviceSecrets', $id),
            'name' => $secret->name,
            'type' => $secret->type,
            'thingId' => $secret->thing_id,
            'pubkeyFingerprint' => $secret->pubkey_fingerprint,
        ];

        if ($this->includeCiphertext) {
            // reason: SPEC §1.6 — ciphertext is a raw base64 string. The
            // server never decrypts; downstream clients (the connector)
            // do that with their private key.
            $payload['valueEncrypted'] = $secret->value_encrypted;
        }

        $payload = $this->emitSingletonNavigationOrExpanded(
            $payload,
            'Thing',
            fn (): string => $links->navigationLink('DeviceSecrets', $id, 'Thing'),
            fn (): ?array => $this->inlineSingleton($request, $secret, 'thing', ThingResource::class),
        );

        return $this->withSelection($payload);
    }
}
