<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers;

use Collaborall\TestbedSensordataServer\Entities\Configuration;
use Collaborall\TestbedSensordataServer\Entities\DeviceModel;
use Collaborall\TestbedSensordataServer\Entities\Sensor;
use Collaborall\TestbedSensordataServer\Exceptions\NotFoundException;
use Collaborall\TestbedSensordataServer\Exceptions\ValidationException as StaValidationException;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\HandlesODataQuery;
use Collaborall\TestbedSensordataServer\Http\Controllers\Concerns\ShapesRq3Entities;
use Collaborall\TestbedSensordataServer\Http\Resources\DeviceModelResource;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException as LaravelValidationException;

/**
 * RQ3 DeviceModel controller — see references/RQ3-SPEC.md §1.2 / §1.8.
 *
 * Full CRUD for the device-template catalogue. Validation is performed
 * inline with Laravel's Validator (re-emitted through the STA-422 envelope)
 * rather than via a per-action FormRequest — keeps the first-round footprint
 * small; FormRequests can be introduced when the wire shape stabilises.
 */
final readonly class DeviceModelController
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

        $query = DeviceModel::query();
        $this->applyODataQuery($query, $request, DeviceModel::class);

        $total = (int) (clone $query)->count();
        $query = $this->applyDefaultOrderBy($query, $request, 'id');

        /** @var Collection<int, DeviceModel> $rows */
        $rows = $query->skip($skip)->take($top)->get();

        $expanded = $this->expandedRelations($request);
        $selected = $this->selectedProperties($request);
        $items = $rows->map(function (DeviceModel $m) use ($request, $expanded, $selected): array {
            $resource = new DeviceModelResource($m);
            $resource->expanded($expanded)->selected($selected);

            return $resource->toArray($request);
        })->all();

        $nextLink = $skip + $top < $total
            ? $this->links->collectionLink('DeviceModels', $this->mergeODataIntoPaging($request, ['$top' => $top, '$skip' => $skip + $top]))
            : null;

        return $this->json($this->envelopeCollection($items, $total, $nextLink), 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $query = DeviceModel::query()->whereKey($id);
        $this->applyODataQuery($query, $request, DeviceModel::class);

        $model = $query->first();
        if ($model === null) {
            throw NotFoundException::forEntity('DeviceModels', $id);
        }

        $resource = new DeviceModelResource($model);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validatePayload($request, required: true);

        $model = DeviceModel::query()->create($this->mapColumns($data));

        return $this->json(
            $this->shapeDeviceModel($this->links, $model),
            201,
            ['Location' => $this->links->selfLink('DeviceModels', (int) $model->id)],
        );
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $model = $this->findOrFail($id);
        $data = $this->validatePayload($request, required: false);

        if ($data !== []) {
            $model->fill($this->mapColumns($data))->save();
        }

        return $this->json($this->shapeDeviceModel($this->links, $model->refresh()), 200);
    }

    public function replace(Request $request, int $id): JsonResponse
    {
        $model = $this->findOrFail($id);
        $data = $this->validatePayload($request, required: true);

        $model->fill([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'config_schema' => $data['configSchema'] ?? [],
            'decoder_ref' => $data['decoderRef'] ?? null,
            'properties' => $data['properties'] ?? [],
        ])->save();

        return $this->json($this->shapeDeviceModel($this->links, $model->refresh()), 200);
    }

    public function destroy(int $id): JsonResponse
    {
        $model = $this->findOrFail($id);
        $model->delete();

        return $this->json(['@iot.id' => $id], 200);
    }

    /**
     * `DeviceModels({id})/Sensors` collection navigation.
     */
    public function sensorsForDeviceModel(Request $request, int $id): JsonResponse
    {
        $model = $this->findOrFail($id);
        [$top, $skip] = $this->paging($request);

        $query = $model->sensors()->getQuery()->orderBy('sensors.id');
        $total = (int) (clone $query)->count();

        /** @var Collection<int, Sensor> $rows */
        $rows = $model->sensors()->orderBy('sensors.id')->skip($skip)->take($top)->get();

        $items = $rows->map(function (Sensor $s): array {
            $sid = (int) $s->id;

            return [
                '@iot.id' => $sid,
                '@iot.selfLink' => $this->links->selfLink('Sensors', $sid),
                'name' => $s->name,
                'description' => $s->description,
                'encodingType' => $s->encoding_type,
                'metadata' => $s->metadata,
            ];
        })->all();

        return $this->json($this->envelopeCollection($items, $total, null), 200);
    }

    /**
     * `DeviceModels({id})/Configurations` collection navigation (includes templates).
     */
    public function configurationsForDeviceModel(Request $request, int $id): JsonResponse
    {
        $this->findOrFail($id);
        [$top, $skip] = $this->paging($request);

        $query = Configuration::query()->where('device_model_id', $id)->orderBy('id');
        $total = (int) (clone $query)->count();

        /** @var Collection<int, Configuration> $rows */
        $rows = $query->skip($skip)->take($top)->get();
        $items = $rows->map(fn (Configuration $c): array => $this->shapeConfiguration($this->links, $c))->all();

        return $this->json($this->envelopeCollection($items, $total, null), 200);
    }

    /**
     * RQ3 §1.8 — `Configurations({id})/DeviceModel` singleton navigation. The
     * ConfigurationResource advertises this link, so it must resolve the
     * parent DeviceModel rather than 405.
     */
    public function forConfiguration(Request $request, int $configurationId): JsonResponse
    {
        /** @var Configuration|null $configuration */
        $configuration = Configuration::query()->find($configurationId);

        if ($configuration === null) {
            throw NotFoundException::forEntity('Configurations', $configurationId);
        }

        $model = $this->findOrFail((int) $configuration->device_model_id);

        $resource = new DeviceModelResource($model);
        $resource->expanded($this->expandedRelations($request))
            ->selected($this->selectedProperties($request));

        return $this->json($resource->toArray($request), 200);
    }

    /**
     * RQ3 §1.2 — `DeviceModels({id})/CompatibleConnectorModels` collection
     * navigation (self-M:N via `device_model_connector_compat`). The
     * DeviceModelResource advertises this link.
     */
    public function compatibleConnectorModelsForDeviceModel(Request $request, int $id): JsonResponse
    {
        $model = $this->findOrFail($id);
        [$top, $skip] = $this->paging($request);

        $query = $model->compatibleConnectorModels()->getQuery()->orderBy('device_models.id');
        $total = (int) (clone $query)->count();

        /** @var Collection<int, DeviceModel> $rows */
        $rows = $model->compatibleConnectorModels()->orderBy('device_models.id')->skip($skip)->take($top)->get();
        $items = $rows->map(fn (DeviceModel $m): array => $this->shapeDeviceModel($this->links, $m))->all();

        return $this->json($this->envelopeCollection($items, $total, null), 200);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, bool $required): array
    {
        $rules = [
            'name' => [$required ? 'required' : 'sometimes', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'configSchema' => ['sometimes', 'nullable', 'array'],
            'decoderRef' => ['sometimes', 'nullable', 'string', 'max:255'],
            'properties' => ['sometimes', 'nullable', 'array'],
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
        if (array_key_exists('name', $data)) {
            $columns['name'] = $data['name'];
        }
        if (array_key_exists('description', $data)) {
            $columns['description'] = $data['description'];
        }
        if (array_key_exists('configSchema', $data)) {
            $columns['config_schema'] = $data['configSchema'];
        }
        if (array_key_exists('decoderRef', $data)) {
            $columns['decoder_ref'] = $data['decoderRef'];
        }
        if (array_key_exists('properties', $data)) {
            $columns['properties'] = $data['properties'];
        }

        return $columns;
    }

    private function findOrFail(int $id): DeviceModel
    {
        /** @var DeviceModel|null $model */
        $model = DeviceModel::query()->find($id);
        if ($model === null) {
            throw NotFoundException::forEntity('DeviceModels', $id);
        }

        return $model;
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
