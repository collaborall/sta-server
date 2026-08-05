<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Support\Phpstan;

use PhpParser\Node\Expr\FuncCall;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\FunctionParameterClosureThisExtension;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;

/**
 * Rebind `$this` inside Pest test closures to the project's own TestCase.
 *
 * Pest declares `it()`, `test()`, `beforeEach()`, `afterEach()` and `describe()`
 * with `@param-closure-this PHPUnit\Framework\TestCase` (see
 * `vendor/pestphp/pest/src/Functions.php`). PHPStan max enforces that
 * annotation literally, so any call to a Laravel test helper inside a Pest
 * closure (`$this->getJson(...)`, `$this->postJson(...)`, `$this->artisan(...)`,
 * `$this->assertDatabaseHas(...)`, ...) trips `method.notFound` because those
 * helpers live on `Illuminate\Foundation\Testing\TestCase`, not on the bare
 * PHPUnit base.
 *
 * The fix has to operate after PHPStan's symbol resolution — a stub file that
 * re-declares Pest's globals with a different `@param-closure-this` cannot
 * resolve a project-local FQN (PHPStan parses stubs in an isolated pass before
 * the analysed-paths autoloader is consulted; see lessons-learned 2026-05-20).
 * The `FunctionParameterClosureThisExtension` interface runs in the Analyser
 * layer instead, where every analysed-path class is already in the symbol
 * table.
 *
 * Registration (in `phpstan.neon`):
 *
 *     services:
 *         -
 *             class: Collaborall\TestbedSensordataServer\Support\Phpstan\PestClosureThisRebinding
 *             arguments:
 *                 testCaseClass: 'Collaborall\TestbedSensordataServer\Tests\TestCase'
 *             tags:
 *                 - phpstan.functionParameterClosureThisExtension
 *
 * Reused by any Laravel+Pest project — only the constructor argument has to
 * change.
 *
 * @see https://phpstan.org/developing-extensions/parameter-closure-this-extensions
 */
final readonly class PestClosureThisRebinding implements FunctionParameterClosureThisExtension
{
    /**
     * Pest's global functions that declare `@param-closure-this TestCase` on
     * their closure parameter. The list is hand-mirrored from Pest 3's
     * `src/Functions.php`; widening it later requires a corresponding entry
     * in Pest's source — adding names that don't ship with Pest is a no-op
     * because `isFunctionSupported()` matches on the function reflection.
     */
    private const array SUPPORTED_FUNCTIONS = [
        'it',
        'test',
        'beforeeach',
        'aftereach',
        'describe',
    ];

    public function __construct(
        private string $testCaseClass,
        private ReflectionProvider $reflectionProvider,
    ) {}

    public function isFunctionSupported(
        FunctionReflection $functionReflection,
        ParameterReflection $parameter,
    ): bool {
        // PHP function names are case-insensitive; normalise both sides.
        if (! in_array(strtolower($functionReflection->getName()), self::SUPPORTED_FUNCTIONS, true)) {
            return false;
        }

        // Only rebind the closure parameter (named `$closure` or `$tests` in
        // Pest's API). Pest's other parameters are scalar (description, name).
        return $parameter->getName() === 'closure' || $parameter->getName() === 'tests';
    }

    public function getClosureThisTypeFromFunctionCall(
        FunctionReflection $functionReflection,
        FuncCall $functionCall,
        ParameterReflection $parameter,
        Scope $scope,
    ): ?Type {
        // Defensive: if the configured TestCase class is not resolvable the
        // extension yields control back to PHPStan (other extensions, then the
        // PHPDoc-declared `@param-closure-this` type). Returning a type that
        // points at a non-existent class would emit `class.notFound` against
        // every closure body and mask the real config mistake.
        if (! $this->reflectionProvider->hasClass($this->testCaseClass)) {
            return null;
        }

        return new ObjectType($this->testCaseClass);
    }
}
