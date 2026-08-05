<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

/**
 * Token emitted by the OData `$filter` {@see Lexer}.
 *
 * Carries the type tag, the literal lexeme (used for error reporting) and
 * the 1-based column position inside the original `$filter` value (also for
 * error reporting). The lexer does not pre-typecast literals — the parser
 * does that when it wraps a token in a `Literal` AST node, so the lexer can
 * stay free of decimal/datetime construction failures.
 */
final readonly class Token
{
    public function __construct(
        public TokenType $type,
        public string $lexeme,
        public int $position,
    ) {}
}
