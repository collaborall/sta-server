<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\Datastream;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * Wraps a paginated set of Datastreams in the OGC SensorThings collection
 * envelope.
 *
 * Implements OGC 15-078r6 § 9.2.2 — the response carries
 *
 *   { "@iot.count": N, "value": [ ... ], "@iot.nextLink": "..." }
 *
 * `@iot.nextLink` is omitted on the final page per § 9.2.6.
 */
final class DatastreamCollection extends JsonResource
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    /**
     * @param iterable<int, Datastream> $datastreams
     */
    public function __construct(
        iterable $datastreams,
        private readonly ?int $total,
        private readonly ?string $nextLink,
    ) {
        parent::__construct($datastreams);
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var iterable<int, Datastream> $datastreams */
        $datastreams = $this->resource;

        $value = [];
        foreach ($datastreams as $datastream) {
            $value[] = new DatastreamResource($datastream)
                ->expanded($this->expandedRelations)
                ->selected($this->selectedProperties)
                ->toArray($request);
        }

        $payload = [];
        if ($this->total !== null) {
            $payload['@iot.count'] = $this->total;
        }
        $payload['value'] = $value;

        if ($this->nextLink !== null) {
            $payload['@iot.nextLink'] = $this->nextLink;
        }

        return $payload;
    }
}
