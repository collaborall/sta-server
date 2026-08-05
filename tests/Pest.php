<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Tests\TestCase;
use Collaborall\TestbedSensordataServer\Tests\Unit\UnitTestCase;

/*
 * Feature tests boot a full Orchestra Testbench application so they can hit
 * routes, run migrations and resolve services from the container. The
 * `Feature/Integration/` subtree houses the heavier integration-style tests
 * (factory writes against the real `pgsql_sta` Postgres) that used to live
 * under `tests/Unit/` for historical reasons (STA-024).
 */
uses(TestCase::class)->in('Feature');

/*
 * Pure-unit tests extend PHPUnit directly to skip Testbench's bootstrap.
 * Pest disallows a single path being claimed by two `uses()` bindings, so
 * the Unit tree is opted-in file-by-file. When a new Unit test is added,
 * opt it in here.
 */
uses(UnitTestCase::class)->in(
    'Architecture/FilterScriptTargetsExistTest.php',
    'Unit/Exceptions/ForbiddenExceptionTest.php',
    'Unit/Exceptions/UnexpectedExceptionTest.php',
    'Unit/Linking',
    'Unit/ODataParser/AstNodeTest.php',
    'Unit/ODataParser/LexerTest.php',
    'Unit/ODataParser/ParserTest.php',
    'Unit/ODataParser/SelectProjectorTest.php',
    'Unit/OpenApi',
    'Unit/Support/Casts/JsonObjectTest.php',
    'Unit/Support/Concerns/HasGeoJsonGeometryColumnsTest.php',
    'Unit/Support/Phpstan/PestClosureThisRebindingTest.php',
    'Unit/Support/StaResponseTest.php',
    'Unit/Services/ServerConfigServiceTest.php',
    'Unit/StaExceptionEnvelopeTest.php',
    'Unit/OpenApiRequiredFieldsTest.php',
);

/*
 * The remaining Unit-tree entries still need the Laravel container. Two
 * narrow reasons survive after STA-024 re-homed the broader integration
 * outliers to `tests/Feature/Integration/`:
 *
 *  - STA-022: factory shape tests poke the real `pgsql_sta` Postgres
 *    (migrate + DB::statement) so they need the Testbench container, not
 *    the lightweight UnitTestCase.
 *  - STA-013: conformance unit tests use the Laravel HTTP facade ::fake()
 *    helper which requires the application container. Pure scenarios talk
 *    to a fake Factory directly; the scenario tests use the facade for
 *    sequenced responses on the same URL.
 */
uses(TestCase::class)->in(
    'Unit/Factories/FactoriesShapeTest.php',
    'Unit/Conformance/ConformanceRunnerTest.php',
    'Unit/Conformance/HtmlReporterTest.php',
    'Unit/Conformance/MatrixUpdaterTest.php',
    'Unit/Conformance/Scenarios/ScenariosTest.php',
);
