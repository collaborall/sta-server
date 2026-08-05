<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\BinaryOp;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\Literal;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\LiteralType;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\PropertyRef;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Ast\UnaryOp;

/**
 * AST invariants — locks the constructor-level rejection of impossible
 * operator strings (defence-in-depth for the visitor's match expressions).
 */
it('rejects unknown binary operator', function (): void {
    $left = new PropertyRef(['x']);
    $right = new Literal(LiteralType::IntegerT, 1, '1');
    expect(fn (): BinaryOp => new BinaryOp('like', $left, $right))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects unknown unary operator', function (): void {
    $operand = new Literal(LiteralType::BoolT, true, 'true');
    expect(fn (): UnaryOp => new UnaryOp('plus', $operand))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects empty property segments', function (): void {
    expect(fn (): PropertyRef => new PropertyRef([]))
        ->toThrow(InvalidArgumentException::class);
});

it('classifies comparison and boolean binary ops', function (): void {
    $eqNode = new BinaryOp('eq', new PropertyRef(['a']), new Literal(LiteralType::IntegerT, 1, '1'));
    $andNode = new BinaryOp('and', $eqNode, $eqNode);

    expect($eqNode->isComparison())->toBeTrue();
    expect($eqNode->isBoolean())->toBeFalse();
    expect($andNode->isBoolean())->toBeTrue();
    expect($andNode->isComparison())->toBeFalse();
});
