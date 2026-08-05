<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\DeviceSecret;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Exceptions\ValidationException as StaValidationException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\ShapesRq3Entities;
use Collaborall\TestbedSensordataServer\Http\Resources\DeviceSecretResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException as LaravelValidationException;

/**
 * RQ3 DeviceSecret controller — see references/RQ3-SPEC.md §1.6 / §1.8.
 *
 * Security contract:
 *   - `value_encrypted` is **NEVER** decrypted server-side.
 *   - `index()` always omits `value_encrypted` from every row.
 *   - `show()` omits `value_encrypted` unless the caller opts in with
 *     `?include=ciphertext` — the ciphertext is then emitted verbatim
 *     (raw base64), still encrypted with the connector's public key.
 *
 * Authorisation (`sta.read`, `sta.write`, plus a separate `secrets.write`
 * capability for mutations) is the host application's responsibility per
 * RULES.md R2.2; the package never gates inside controllers.
 */
final readonly class DeviceSecretController
{
    use HandlesODataQuery;
    use ShapesRq3Entities;

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->paging($request);
        $query = DeviceSecret::query();
        $this->applyODataQuery($query, $request, DeviceSecret::class);

        $total = (int) (clone $query)->count();
        $query = $this->applyDefaultOrderBy($query, $request, 'id');

        /** @var Collection<int, DeviceSecret> $rows */
        $rows = $query->skip($skip)->take($top)->get();

        // reason: SPEC §1.6 — list never carries ciphertext, regardless of query string.
        $expanded = $this->expandedRelations($request);
        $selected = $this->selectedProperties($request);
        $items = $rows->map(function (DeviceSecret $s) use ($request, $expanded, $selected): array {
            $resource = new DeviceSecretResource($s);
            $resource->expanded($expanded)->selected($selected);

            return $resource->toArray($request);
        })->all();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('DeviceSecrets', $this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        return $this->json($this->envelopeCollection($items, $total, $nextLink), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = DeviceSecret::query()->whereKey($id);
        $this->applyODataQuery($query, $request, DeviceSecret::class);

        $secret = $query->first();
        if ($secret === null) {
            throw NotFoundException::forEntity('DeviceSecrets', $id);
        }

        $resource = new DeviceSecretResource($secret);
        $resource->withCiphertext($this->wantsCiphertext($request))
            ->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request, required: true);
        $this->assertThingExists($this->intFromValidated($data['thingId']));

        $secret = DeviceSecret::query()->create([
            'thing_id' => $data['thingId'],
            'name' => $data['name'],
            'type' => $data['type'],
            'value_encrypted' => $data['valueEncrypted'],
            'pubkey_fingerprint' => $data['pubkeyFingerprint'],
        ]);

        return $this->json(
            $this->shapeDeviceSecret($this->links, $secret, false),
            201,
            ['Location' => $this->links->selfLink('DeviceSecrets', (int) $secret->id)],
        );
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $secret = $this->findOrFail($id);
        $data = $this->validatePayload($request, required: false);

        if ($data !== []) {
            if (isset($data['thingId'])) {
                $this->assertThingExists($this->intFromValidated($data['thingId']));
            }
            $secret->fill($this->mapColumns($data))->save();
        }

        return $this->json($this->shapeDeviceSecret($this->links, $secret->refresh(), false), 200);
    }

    public function replace(Request $request, int $id): JsonResponse
    {
        $secret = $this->findOrFail($id);
        $data = $this->validatePayload($request, required: true);
        $this->assertThingExists($this->intFromValidated($data['thingId']));

        $secret->fill([
            'thing_id' => $data['thingId'],
            'name' => $data['name'],
            'type' => $data['type'],
            'value_encrypted' => $data['valueEncrypted'],
            'pubkey_fingerprint' => $data['pubkeyFingerprint'],
        ])->save();

        return $this->json($this->shapeDeviceSecret($this->links, $secret->refresh(), false), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $secret = $this->findOrFail($id);
        $secret->delete();

        return $this->json(['@iot.id' => $id], 200);
    }

    /**
     * `Things({id})/DeviceSecrets` nested collection.
     */
    public function secretsForThing(Request $request, int $thingId): JsonResponse
    {
        $this->assertThingExists($thingId);

        [$top, $skip] = $this->paging($request);
        $query = DeviceSecret::query()->where('thing_id', $thingId)->orderBy('id');
        $total = (int) (clone $query)->count();

        /** @var Collection<int, DeviceSecret> $rows */
        $rows = $query->skip($skip)->take($top)->get();
        $items = $rows->map(fn (DeviceSecret $s): array => $this->shapeDeviceSecret($this->links, $s, false))->all();

        return $this->json($this->envelopeCollection($items, $total, null), 200);
    }

    private function wantsCiphertext(Request $request): bool
    {
        $include = $request->query('include');
        if (! is_string($include)) {
            return false;
        }
        // reason: SPEC §1.8 — caller opts in with `?include=ciphertext`.
        $parts = array_map(trim(...), explode(',', $include));

        return in_array('ciphertext', $parts, true);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $required): array
    {
        $rules = [
            'thingId' => [$required ? 'required' : 'sometimes', 'integer'],
            'name' => [$required ? 'required' : 'sometimes', 'string', 'max:255'],
            'type' => [$required ? 'required' : 'sometimes', 'string', 'max:32'],
            'valueEncrypted' => [$required ? 'required' : 'sometimes', 'string'],
            'pubkeyFingerprint' => [$required ? 'required' : 'sometimes', 'string', 'max:64'],
        ];

        try {
            /** @var array<string, mixed> $validated */
            $validated = Validator::make($request->all(), $rules)->validate();

            return $validated;
        } catch (LaravelValidationException $e) {
            throw StaValidationException::fromLaravel($e);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function mapColumns(array $data): array
    {
        $columns = [];
        if (array_key_exists('thingId', $data)) {
            $columns['thing_id'] = $data['thingId'];
        }
        if (array_key_exists('name', $data)) {
            $columns['name'] = $data['name'];
        }
        if (array_key_exists('type', $data)) {
            $columns['type'] = $data['type'];
        }
        if (array_key_exists('valueEncrypted', $data)) {
            $columns['value_encrypted'] = $data['valueEncrypted'];
        }
        if (array_key_exists('pubkeyFingerprint', $data)) {
            $columns['pubkey_fingerprint'] = $data['pubkeyFingerprint'];
        }

        return $columns;
    }

    private function assertThingExists(int $thingId): void
    {
        if (Thing::query()->whereKey($thingId)->doesntExist()) {
            throw StaValidationException::forField('thingId', 'Referenced Thing does not exist.');
        }
    }

    private function findOrFail(int $id): DeviceSecret
    {
        /** @var DeviceSecret|null $secret */
        $secret = DeviceSecret::query()->find($id);
        if ($secret === null) {
            throw NotFoundException::forEntity('DeviceSecrets', $id);
        }

        return $secret;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function paging(Request $request): array
    {
        $defaultTop = $this->intFromValidated($this->config->get('sensorthings.pagination.default_top', 100));
        $maxTop = $this->intFromValidated($this->config->get('sensorthings.pagination.max_top', 10_000));
        $top = (int) $request->query('$top', (string) $defaultTop);
        $skip = (int) $request->query('$skip', '0');
        $top = $top > 0 ? min($top, $maxTop) : $defaultTop;
        $skip = max(0, $skip);

        return [$top, $skip];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $extraHeaders
     */
    private function json(array $payload, int $status, array $extraHeaders = []): JsonResponse
    {
        $headers = ['Content-Type' => 'application/json;charset=UTF-8'] + $extraHeaders;

        return new JsonResponse(
            data: $payload,
            status: $status,
            headers: $headers,
            options: JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }
}
