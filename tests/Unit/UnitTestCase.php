<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Unit;

use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/**
 * Lightweight base for the Pest Unit suite (STA-015).
 *
 * Extends PHPUnit directly — no Orchestra Testbench, no Laravel container,
 * no service-provider boot. Unit tests that touch the container or the
 * database (migrate, DB::, app()) must opt back into the Feature TestCase
 * via an explicit `uses(\Collaborall\TestbedSensordataServer\Tests\TestCase::class)`
 * binding in `tests/Pest.php` for the relevant path.
 */
abstract class UnitTestCase extends PHPUnitTestCase {}
