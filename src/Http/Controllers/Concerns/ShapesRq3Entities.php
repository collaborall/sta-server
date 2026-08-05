<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Controllers\Concerns;

use Collaborall\TestbedSensordataServer\Entities\Configuration;
use Collaborall\TestbedSensordataServer\Entities\DeviceModel;
use Collaborall\TestbedSensordataServer\Entities\DeviceSecret;
use Collaborall\TestbedSensordataServer\Entities\Task;
use Collaborall\TestbedSensordataServer\Entities\TaskingCapability;
use Collaborall\TestbedSensordataServer\Services\Linking\IotLinkBuilder;
use Illuminate\Database\Eloquent\Model;
use stdClass;

/**
 * Shared OGC-shape emission for the RQ3 entity controllers
 * (DeviceModel, Configuration, DeviceSecret, TaskingCapability, Task).
 *
 * The existing OGC entities (Thing, Sensor, …) ship dedicated Resource /
 * Collection classes; the RQ3 contract carries the same `@iot.id` /
 * `@iot.selfLink` envelope but the entity surface is broader and we
 * intentionally keep the first round lean — one helper trait emitting
 * the canonical shape per entity is enough to lock the wire format. The
 * Resource/Collection classes can be introduced later without breaking
 * clients.
 */
trait ShapesRq3Entities
{
    /**
     * Type-narrow a validated `integer`-rule value to int for PHPStan.
     *
     * Laravel's `integer` rule accepts int and numeric strings without
     * casting; this helper keeps the cast safe under `strict_types` and
     * silences `cast.mixed` once the value has been through the validator.
     */
    private function intFromValidated(mixed $value): int
    {
        assert(is_int($value) || is_string($value) || is_float($value));

        return (int) $value;
    }

    /**
     * @return array<string, mixed>
     */
    private function shapeDeviceModel(IotLinkBuilder $links, DeviceModel $model): array
    {
        $id = (int) $model->id;

        return [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('DeviceModels', $id),
            'name' => $model->name,
            'description' => $model->description,
            'configSchema' => $model->config_schema ?? new stdClass,
            'decoderRef' => $model->decoder_ref,
            'properties' => $model->properties ?? new stdClass,
            'Sensors@iot.navigationLink' => $links->navigationLink('DeviceModels', $id, 'Sensors'),
            'CompatibleConnectorModels@iot.navigationLink' => $links->navigationLink('DeviceModels', $id, 'CompatibleConnectorModels'),
            'Configurations@iot.navigationLink' => $links->navigationLink('DeviceModels', $id, 'Configurations'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shapeConfiguration(IotLinkBuilder $links, Configuration $config): array
    {
        $id = (int) $config->id;

        $shape = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('Configurations', $id),
            'status' => $config->status,
            'validFrom' => $config->valid_from->toIso8601ZuluString(),
            'thingId' => $config->thing_id,
            'deviceModelId' => $config->device_model_id,
            'payload' => $config->payload ?? new stdClass,
            'schemaSnapshot' => $config->schema_snapshot ?? new stdClass,
            'DeviceModel@iot.navigationLink' => $links->navigationLink('Configurations', $id, 'DeviceModel'),
        ];

        if ($config->thing_id !== null) {
            $shape['Thing@iot.navigationLink'] = $links->navigationLink('Configurations', $id, 'Thing');
        }

        return $shape;
    }

    /**
     * @return array<string, mixed>
     */
    private function shapeDeviceSecret(IotLinkBuilder $links, DeviceSecret $secret, bool $includeCiphertext): array
    {
        $id = (int) $secret->id;

        $shape = [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('DeviceSecrets', $id),
            'name' => $secret->name,
            'type' => $secret->type,
            'thingId' => $secret->thing_id,
            'pubkeyFingerprint' => $secret->pubkey_fingerprint,
            'Thing@iot.navigationLink' => $links->navigationLink('DeviceSecrets', $id, 'Thing'),
        ];

        if ($includeCiphertext) {
            // reason: SPEC §1.6 — ciphertext is a raw base64 string. The
            // server never decrypts; downstream clients (the connector)
            // do that with their private key.
            $shape['valueEncrypted'] = $secret->value_encrypted;
        }

        return $shape;
    }

    /**
     * @return array<string, mixed>
     */
    private function shapeTaskingCapability(IotLinkBuilder $links, TaskingCapability $cap): array
    {
        $id = (int) $cap->id;

        return [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('TaskingCapabilities', $id),
            'name' => $cap->name,
            'description' => $cap->description,
            'thingId' => $cap->thing_id,
            'taskingParameters' => $cap->tasking_parameters ?? new stdClass,
            'properties' => $cap->properties ?? new stdClass,
            'Thing@iot.navigationLink' => $links->navigationLink('TaskingCapabilities', $id, 'Thing'),
            'Tasks@iot.navigationLink' => $links->navigationLink('TaskingCapabilities', $id, 'Tasks'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function shapeTask(IotLinkBuilder $links, Task $task): array
    {
        $id = (int) $task->id;

        return [
            '@iot.id' => $id,
            '@iot.selfLink' => $links->selfLink('Tasks', $id),
            'creationTime' => $task->creation_time->toIso8601ZuluString(),
            'taskingParameters' => $task->tasking_parameters ?? new stdClass,
            'status' => $task->status,
            'result' => $task->result,
            'startedAt' => $task->started_at?->toIso8601ZuluString(),
            'completedAt' => $task->completed_at?->toIso8601ZuluString(),
            'taskingCapabilityId' => $task->tasking_capability_id,
            'TaskingCapability@iot.navigationLink' => $links->navigationLink('Tasks', $id, 'TaskingCapability'),
        ];
    }

    /**
     * Wrap a list of pre-shaped rows in the OGC collection envelope.
     *
     * `$total` is null when the client did not request the inline count
     * (`$count` absent or `$count=false`); the envelope then omits
     * `@iot.count` per OGC § 9.3.2.9.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<string, mixed>
     */
    private function envelopeCollection(array $items, ?int $total, ?string $nextLink): array
    {
        $payload = [];
        if ($total !== null) {
            $payload['@iot.count'] = $total;
        }
        $payload['value'] = $items;

        if ($nextLink !== null) {
            $payload['@iot.nextLink'] = $nextLink;
        }

        return $payload;
    }

    /**
     * Dispatch a single row to its shape helper based on entity type.
     *
     * @return array<string, mixed>
     */
    private function shape(IotLinkBuilder $links, Model $row): array
    {
        return match (true) {
            $row instanceof DeviceModel => $this->shapeDeviceModel($links, $row),
            $row instanceof Configuration => $this->shapeConfiguration($links, $row),
            $row instanceof DeviceSecret => $this->shapeDeviceSecret($links, $row, false),
            $row instanceof TaskingCapability => $this->shapeTaskingCapability($links, $row),
            $row instanceof Task => $this->shapeTask($links, $row),
            default => ['@iot.id' => $row->getKey()],
        };
    }
}
