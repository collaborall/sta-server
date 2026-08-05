<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\Conformance;

/**
 * Three-state outcome for assertions, scenarios, and conformance classes.
 *
 * `Partial` is used when some assertions in a scenario passed but at least
 * one was a deliberate deviation that we document in OGC-COMPLIANCE.md
 * (e.g. response-body shape, error envelope shape). The matrix updater
 * surfaces partials as `pass` with a notes annotation so a CI failure
 * never masks a documented deviation.
 */
enum Status: string
{
    case Pass = 'pass';
    case Partial = 'partial';
    case Fail = 'fail';
    case Skipped = 'skipped';

    public function worseThan(self $other): bool
    {
        return $this->severity() > $other->severity();
    }

    private function severity(): int
    {
        return match ($this) {
            self::Pass => 0,
            self::Skipped => 1,
            self::Partial => 2,
            self::Fail => 3,
        };
    }
}
