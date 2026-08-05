<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Http\Resources;

use Collaborall\TestbedSensordataServer\Entities\Thing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Override;

/**
 * Wraps a paginated set of Things in the OGC SensorThings collection
 * envelope.
 *
 * Implements OGC 15-078r6 § 9.2.2 — the response carries
 *
 *   { "@iot.count": N, "value": [ ... ], "@iot.nextLink": "..." }
 *
 * `@iot.count` is always emitted (Should-Have per MOSCOW, but pagination is
 * Must per RULES.md R4.6 and the count is cheap to compute alongside it).
 * `@iot.nextLink` is omitted when the current page is the last one — OGC
 * 15-078r6 § 9.2.6 explicitly mandates this behaviour.
 */
final class ThingCollection extends JsonResource
{
    use EmitsExpandedRelations;
    use EmitsSelectedProperties;

    /**
     * @param iterable<int, Thing> $things
     */
    public function __construct(
        iterable $things,
        private readonly ?int $total,
        private readonly ?string $nextLink,
    ) {
        parent::__construct($things);
    }

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(Request $request): array
    {
        /** @var iterable<int, Thing> $things */
        $things = $this->resource;

        $value = [];
        foreach ($things as $thing) {
            $value[] = new ThingResource($thing)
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
