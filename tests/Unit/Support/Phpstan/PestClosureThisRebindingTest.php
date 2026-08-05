<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Support\Phpstan\PestClosureThisRebinding;
use Collaborall\TestbedSensordataServer\Tests\TestCase;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\FunctionReflection;
use PHPStan\Reflection\ParameterReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

/*
 * Locks the contract of the PHPStan extension that rebinds `$this` inside
 * Pest closures from `PHPUnit\Framework\TestCase` to the project's own
 * `Tests\TestCase`. See `src/Support/Phpstan/PestClosureThisRebinding.php`
 * and ADR-0017.
 *
 * `createMock()` is protected on PHPUnit's TestCase, so the stubs have to be
 * built via a small reflection-bridge that reaches over the visibility
 * barrier. The stubs themselves never run as part of the production code —
 * they exist purely so PHPStan's `FunctionParameterClosureThisExtension`
 * interface can be satisfied with the minimum surface our extension calls
 * (`getName()` on FunctionReflection and ParameterReflection, `hasClass()`
 * on ReflectionProvider). The Scope dependency is a pure passthrough.
 */

/**
 * @template T of object
 *
 * @param class-string<T> $class
 * @return T&MockObject
 */
function mockOnTestCase(PHPUnitTestCase $testCase, string $class): MockObject
{
    $createMock = new ReflectionMethod($testCase, 'createMock');
    /** @var T&MockObject $mock */
    $mock = $createMock->invoke($testCase, $class);

    return $mock;
}

function makeReflectionProvider(PHPUnitTestCase $testCase, bool $classExists): ReflectionProvider
{
    $mock = mockOnTestCase($testCase, ReflectionProvider::class);
    $mock->method('hasClass')->willReturn($classExists);

    /** @var ReflectionProvider&MockObject $mock */
    return $mock;
}

function makeFunctionReflection(PHPUnitTestCase $testCase, string $name): FunctionReflection
{
    $mock = mockOnTestCase($testCase, FunctionReflection::class);
    $mock->method('getName')->willReturn($name);

    /** @var FunctionReflection&MockObject $mock */
    return $mock;
}

function makeParameterReflection(PHPUnitTestCase $testCase, string $name): ParameterReflection
{
    $mock = mockOnTestCase($testCase, ParameterReflection::class);
    $mock->method('getName')->willReturn($name);

    /** @var ParameterReflection&MockObject $mock */
    return $mock;
}

function makeScope(PHPUnitTestCase $testCase): Scope
{
    /** @var Scope&MockObject $mock */
    $mock = mockOnTestCase($testCase, Scope::class);

    return $mock;
}

it('isFunctionSupported returns true for Pest functions with the closure parameter', function (string $function): void {
    $extension = new PestClosureThisRebinding(
        TestCase::class,
        makeReflectionProvider($this, classExists: true),
    );

    $supported = $extension->isFunctionSupported(
        makeFunctionReflection($this, $function),
        makeParameterReflection($this, 'closure'),
    );

    expect($supported)->toBeTrue();
})->with(['it', 'test', 'beforeEach', 'afterEach', 'describe']);

it('isFunctionSupported is case-insensitive — PHP function names match case-insensitively', function (): void {
    $extension = new PestClosureThisRebinding(
        TestCase::class,
        makeReflectionProvider($this, classExists: true),
    );

    $supported = $extension->isFunctionSupported(
        makeFunctionReflection($this, 'IT'),
        makeParameterReflection($this, 'closure'),
    );

    expect($supported)->toBeTrue();
});

it('isFunctionSupported returns false for non-Pest functions', function (string $function): void {
    $extension = new PestClosureThisRebinding(
        TestCase::class,
        makeReflectionProvider($this, classExists: true),
    );

    $supported = $extension->isFunctionSupported(
        makeFunctionReflection($this, $function),
        makeParameterReflection($this, 'closure'),
    );

    expect($supported)->toBeFalse();
})->with(['expect', 'beforeAll', 'afterAll', 'array_map', 'uses']);

it('isFunctionSupported returns false for non-closure parameters of supported functions', function (string $parameterName): void {
    $extension = new PestClosureThisRebinding(
        TestCase::class,
        makeReflectionProvider($this, classExists: true),
    );

    $supported = $extension->isFunctionSupported(
        makeFunctionReflection($this, 'it'),
        makeParameterReflection($this, $parameterName),
    );

    expect($supported)->toBeFalse();
})->with(['description', 'name', 'data']);

it('isFunctionSupported accepts the alternative parameter name `tests` used by describe()', function (): void {
    $extension = new PestClosureThisRebinding(
        TestCase::class,
        makeReflectionProvider($this, classExists: true),
    );

    $supported = $extension->isFunctionSupported(
        makeFunctionReflection($this, 'describe'),
        makeParameterReflection($this, 'tests'),
    );

    expect($supported)->toBeTrue();
});

it('getClosureThisTypeFromFunctionCall returns a Type for the configured TestCase class', function (): void {
    $extension = new PestClosureThisRebinding(
        TestCase::class,
        makeReflectionProvider($this, classExists: true),
    );

    $type = $extension->getClosureThisTypeFromFunctionCall(
        makeFunctionReflection($this, 'it'),
        new FuncCall(new Name('it')),
        makeParameterReflection($this, 'closure'),
        makeScope($this),
    );

    expect($type)->not->toBeNull();
    expect($type?->isObject()->yes())->toBeTrue();
    expect($type?->getObjectClassNames())->toBe([TestCase::class]);
});

it('getClosureThisTypeFromFunctionCall returns null when the configured TestCase class does not exist — graceful fallback', function (): void {
    $extension = new PestClosureThisRebinding(
        'Some\\NonExistent\\TestCase',
        makeReflectionProvider($this, classExists: false),
    );

    $type = $extension->getClosureThisTypeFromFunctionCall(
        makeFunctionReflection($this, 'it'),
        new FuncCall(new Name('it')),
        makeParameterReflection($this, 'closure'),
        makeScope($this),
    );

    expect($type)->toBeNull();
});

it('accepts any TestCase FQN passed via constructor — the extension is project-agnostic', function (): void {
    $custom = 'My\\App\\Tests\\TestCase';
    $extension = new PestClosureThisRebinding(
        $custom,
        makeReflectionProvider($this, classExists: true),
    );

    $type = $extension->getClosureThisTypeFromFunctionCall(
        makeFunctionReflection($this, 'test'),
        new FuncCall(new Name('test')),
        makeParameterReflection($this, 'closure'),
        makeScope($this),
    );

    expect($type)->not->toBeNull();
    expect($type?->isObject()->yes())->toBeTrue();
    expect($type?->getObjectClassNames())->toBe([$custom]);
});
