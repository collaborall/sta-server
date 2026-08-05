<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance;

/**
 * One assertion outcome inside a conformance scenario.
 *
 * STA-013 — keeps the per-step record granular so the HTML report can
 * surface exactly which OGC requirement passed or failed. The `spec`
 * field carries the OGC 15-078r6 section number; the report links it.
 */
final readonly class AssertionResult
{
    public function __construct(
        public string $name,
        public Status $status,
        public string $message = '',
        public ?string $spec = null,
    ) {}

    public function passed(): bool
    {
        return $this->status === Status::Pass;
    }

    /**
     * @return array{name:string,status:string,message:string,spec:?string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'status' => $this->status->value,
            'message' => $this->message,
            'spec' => $this->spec,
        ];
    }
}
