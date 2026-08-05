<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\Observation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * Wraps a paginated set of Observations in the OGC SensorThings collection
 * envelope.
 *
 * Implements OGC 15-078r6 § 9.2.2:
 *
 *   { "@iot.count": N, "value": [ ... ], "@iot.nextLink": "..." }
 *
 * `@iot.nextLink` is omitted on the final page per § 9.2.6.
 */
final class ObservationCollection extends JsonResource
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    /**
     * `$total` is null when the client did not ask for the inline count
     * (`$count` absent or `$count=false`, OGC § 9.3.2.9 default) — the
     * envelope then omits `@iot.count` and no `COUNT(*)` was run.
     *
     * @param iterable<int, Observation> $observations
     */
    public function __construct(
        iterable $observations,
        private readonly ?int $total,
        private readonly ?string $nextLink,
    ) {
        parent::__construct($observations);
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var iterable<int, Observation> $observations */
        $observations = $this->resource;

        $value = [];
        foreach ($observations as $observation) {
            $value[] = new ObservationResource($observation)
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
