<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Tasking;

use Collaborall\TestbedSensordataServer\Entities\Task;
use Illuminate\Contracts\Config\Repository as Config;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\MqttClientException;
use PhpMqtt\Client\MqttClient;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Publishes Task state changes onto the OGC SensorThings MQTT topic
 * `{topic_prefix}/Tasks/{taskingCapabilityId}` whenever a Task enters
 * `pending` — see references/RQ3-SPEC.md §2.
 *
 * The publish is best-effort: when no broker is configured (env
 * `STA_MQTT_HOST` empty) we log a warning and return so that the
 * synchronous HTTP request that triggered the task POST still succeeds.
 * Connectors that miss the MQTT message can always discover pending tasks
 * by polling `GET /Tasks?$filter=status eq 'pending'`.
 */
final readonly class TaskMqttPublisher
{
    public function __construct(
        private Config $config,
        private LoggerInterface $logger,
    ) {}

    public function publish(Task $task): void
    {
        if ($task->status !== 'pending') {
            return;
        }

        $host = $this->stringConfig('sensorthings.mqtt.publish.host');
        if ($host === null || $host === '') {
            $this->logger->warning('sta.tasking.mqtt.disabled', [
                'task_id' => $task->id,
                'reason' => 'STA_MQTT_HOST not configured; connectors must poll for pending tasks.',
            ]);

            return;
        }

        if (! class_exists(MqttClient::class)) {
            // reason: composer install on the host may lag behind the code
            // change that added `php-mqtt/client` to require. Surface as a
            // warning rather than a 500 — same fallback as no-broker.
            $this->logger->warning('sta.tasking.mqtt.library_missing', [
                'task_id' => $task->id,
                'reason' => 'php-mqtt/client not installed; run composer install.',
            ]);

            return;
        }

        $portRaw = $this->config->get('sensorthings.mqtt.publish.port', 1883);
        assert(is_int($portRaw) || is_string($portRaw) || is_float($portRaw));
        $port = (int) $portRaw;
        $tls = (bool) $this->config->get('sensorthings.mqtt.publish.tls', false);
        $username = $this->stringConfig('sensorthings.mqtt.publish.username');
        $password = $this->stringConfig('sensorthings.mqtt.publish.password');
        $topicPrefix = $this->stringConfig('sensorthings.mqtt.publish.topic_prefix') ?? 'v1.1';
        $clientIdPrefix = $this->stringConfig('sensorthings.mqtt.publish.client_id_prefix') ?? 'sta-server';

        $topic = trim($topicPrefix, '/').'/Tasks/'.$task->tasking_capability_id;
        $payload = $this->encodePayload($task, $topicPrefix);
        $clientId = $clientIdPrefix.'-'.bin2hex(random_bytes(4));

        try {
            $settings = new ConnectionSettings;
            $settings = $settings->setUseTls($tls)->setConnectTimeout(5)->setSocketTimeout(5);
            if ($username !== null) {
                $settings = $settings->setUsername($username);
            }
            if ($password !== null) {
                $settings = $settings->setPassword($password);
            }

            $client = new MqttClient($host, $port, $clientId);
            $client->connect($settings, true);
            $client->publish($topic, $payload, MqttClient::QOS_AT_LEAST_ONCE, false);
            $client->disconnect();
            // @phpstan-ignore catch.neverThrown (MqttClient::connect()/publish() throw MqttClientException at runtime; phpstan can't see it via the library's @throws)
        } catch (MqttClientException|Throwable $e) {
            // reason: never let a broker outage break the synchronous Task
            // creation. Connectors fall back to polling — log loudly so an
            // operator catches the regression.
            $this->logger->warning('sta.tasking.mqtt.publish_failed', [
                'task_id' => $task->id,
                'topic' => $topic,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function encodePayload(Task $task, string $topicPrefix): string
    {
        $payload = [
            '@iot.id' => $task->id,
            'creationTime' => $task->creation_time->toIso8601ZuluString(),
            'status' => $task->status,
            'taskingParameters' => $task->tasking_parameters,
            'taskingCapability@iot.navigationLink' => '/'.trim($topicPrefix, '/')
                .'/TaskingCapabilities('.$task->tasking_capability_id.')',
        ];

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? '{}' : $json;
    }

    private function stringConfig(string $key): ?string
    {
        $value = $this->config->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
