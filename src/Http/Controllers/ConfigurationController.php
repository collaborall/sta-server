<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\Configuration;
use Collaborall\TestbedSensordataServer\Entities\DeviceModel;
use Collaborall\TestbedSensordataServer\Entities\Thing;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Exceptions\ValidationException as StaValidationException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\ShapesRq3Entities;
use Collaborall\TestbedSensordataServer\Http\Resources\ConfigurationResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException as LaravelValidationException;

/**
 * RQ3 Configuration controller — see references/RQ3-SPEC.md §1.5 / §1.8.
 *
 * Application-level invariants are enforced inline:
 *   - Only one `status='active'` Configuration per `thing_id`. When a POST /
 *     PATCH would create a second active row we instead demote the previous
 *     one to `inactive` (idempotent, mirrors connector handlers in SPEC §3.3).
 *   - Templates carry `thing_id = NULL` and `status='template'`. Templates
 *     are never demoted.
 *
 * Validation status enum: created | active | inactive | removed | template.
 */
final readonly class ConfigurationController
{
    use HandlesODataQuery;
    use ShapesRq3Entities;

    /** @var list<string> */
    private const array STATUSES = ['created', 'active', 'inactive', 'removed', 'template'];

    public function __construct(
        private IotLinkBuilder $links,
        private Config $config,
    ) {}

    public function index(Request $request): JsonResponse
    {
        [$top, $skip] = $this->paging($request);
        $query = Configuration::query();
        $this->applyODataQuery($query, $request, Configuration::class);

        $total = (int) (clone $query)->count();
        $query = $this->applyDefaultOrderBy($query, $request, 'id');

        /** @var Collection<int, Configuration> $rows */
        $rows = $query->skip($skip)->take($top)->get();

        $expanded = $this->expandedRelations($request);
        $selected = $this->selectedProperties($request);
        $items = $rows->map(function (Configuration $c) use ($request, $expanded, $selected): array {
            $resource = new ConfigurationResource($c);
            $resource->expanded($expanded)->selected($selected);

            return $resource->toArray($request);
        })->all();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('Configurations', $this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        return $this->json($this->envelopeCollection($items, $total, $nextLink), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = Configuration::query()->whereKey($id);
        $this->applyODataQuery($query, $request, Configuration::class);

        $config = $query->first();
        if ($config === null) {
            throw NotFoundException::forEntity('Configurations', $id);
        }

        $resource = new ConfigurationResource($config);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request, required: true);

        $this->assertReferences($data);
        $config = Configuration::query()->create($this->mapColumns($data, defaultsForCreate: true));
        $this->enforceSingleActive($config);

        return $this->json(
            $this->shapeConfiguration($this->links, $config),
            201,
            ['Location' => $this->links->selfLink('Configurations', (int) $config->id)],
        );
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $config = $this->findOrFail($id);
        $data = $this->validatePayload($request, required: false);

        if ($data !== []) {
            $this->assertReferences($data);
            $config->fill($this->mapColumns($data, defaultsForCreate: false))->save();
            $this->enforceSingleActive($config);
        }

        return $this->json($this->shapeConfiguration($this->links, $config->refresh()), 200);
    }

    public function replace(Request $request, int $id): JsonResponse
    {
        $config = $this->findOrFail($id);
        $data = $this->validatePayload($request, required: true);
        $this->assertReferences($data);

        $config->fill([
            'thing_id' => $data['thingId'] ?? null,
            'device_model_id' => $data['deviceModelId'],
            'status' => $data['status'],
            'valid_from' => $data['validFrom'] ?? now(),
            'payload' => $data['payload'] ?? [],
            'schema_snapshot' => $data['schemaSnapshot'] ?? [],
        ])->save();
        $this->enforceSingleActive($config);

        return $this->json($this->shapeConfiguration($this->links, $config->refresh()), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $config = $this->findOrFail($id);
        $config->delete();

        return $this->json(['@iot.id' => $id], 200);
    }

    /**
     * `Things({id})/Configurations` nested collection.
     */
    public function configurationsForThing(Request $request, int $thingId): JsonResponse
    {
        if (Thing::query()->whereKey($thingId)->doesntExist()) {
            throw NotFoundException::forEntity('Things', $thingId);
        }

        [$top, $skip] = $this->paging($request);
        $query = Configuration::query()->where('thing_id', $thingId)->orderBy('id');
        $total = (int) (clone $query)->count();

        /** @var Collection<int, Configuration> $rows */
        $rows = $query->skip($skip)->take($top)->get();
        $items = $rows->map(fn (Configuration $c): array => $this->shapeConfiguration($this->links, $c))->all();

        return $this->json($this->envelopeCollection($items, $total, null), 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $required): array
    {
        $rules = [
            'thingId' => ['sometimes', 'nullable', 'integer'],
            'deviceModelId' => [$required ? 'required' : 'sometimes', 'integer'],
            'status' => [$required ? 'required' : 'sometimes', 'string', 'in:'.implode(',', self::STATUSES)],
            'validFrom' => ['sometimes', 'nullable', 'date'],
            'payload' => ['sometimes', 'nullable', 'array'],
            'schemaSnapshot' => ['sometimes', 'nullable', 'array'],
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
     */
    private function assertReferences(array $data): void
    {
        if (isset($data['thingId'])
            && Thing::query()->whereKey($this->intFromValidated($data['thingId']))->doesntExist()) {
            throw StaValidationException::forField('thingId', 'Referenced Thing does not exist.');
        }
        if (isset($data['deviceModelId'])
            && DeviceModel::query()->whereKey($this->intFromValidated($data['deviceModelId']))->doesntExist()) {
            throw StaValidationException::forField('deviceModelId', 'Referenced DeviceModel does not exist.');
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function mapColumns(array $data, bool $defaultsForCreate): array
    {
        $columns = [];
        if (array_key_exists('thingId', $data)) {
            $columns['thing_id'] = $data['thingId'];
        }
        if (array_key_exists('deviceModelId', $data)) {
            $columns['device_model_id'] = $data['deviceModelId'];
        }
        if (array_key_exists('status', $data)) {
            $columns['status'] = $data['status'];
        }
        if (array_key_exists('validFrom', $data)) {
            $columns['valid_from'] = $data['validFrom'];
        } elseif ($defaultsForCreate) {
            $columns['valid_from'] = now();
        }
        if (array_key_exists('payload', $data)) {
            $columns['payload'] = $data['payload'];
        }
        if (array_key_exists('schemaSnapshot', $data)) {
            $columns['schema_snapshot'] = $data['schemaSnapshot'];
        }

        return $columns;
    }

    /**
     * Demote any other active row on the same Thing — keeps the SPEC §1.5
     * "max 1 active per thing_id" invariant.
     */
    private function enforceSingleActive(Configuration $config): void
    {
        if ($config->status !== 'active' || $config->thing_id === null) {
            return;
        }

        Configuration::query()
            ->where('thing_id', $config->thing_id)
            ->where('id', '!=', $config->id)
            ->where('status', 'active')
            ->update(['status' => 'inactive']);
    }

    private function findOrFail(int $id): Configuration
    {
        /** @var Configuration|null $config */
        $config = Configuration::query()->find($id);
        if ($config === null) {
            throw NotFoundException::forEntity('Configurations', $id);
        }

        return $config;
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
