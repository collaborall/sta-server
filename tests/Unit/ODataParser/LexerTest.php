<?php

declare(strict_types=1);

use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Lexer;
use Collaborall\TestbedSensordataServer\Services\ODataParser\Token;
use Collaborall\TestbedSensordataServer\Services\ODataParser\TokenType;

/**
 * Lexer coverage — every token class the v1 `$filter` surface admits.
 *
 * Locks the case-insensitive keyword recognition, position-aware error
 * reporting, single-quote string escaping (OData v4 ABNF), and the
 * number-vs-datetime disambiguation rule (the four-digit-head test).
 */
it('tokenises every comparison operator', function (): void {
    $tokens = new Lexer('a eq 1 ne 2 gt 3 ge 4 lt 5 le 6')->tokenise();

    $types = array_map(static fn (Token $t): TokenType => $t->type, $tokens);
    expect($types)->toBe([
        TokenType::Identifier, TokenType::Eq, TokenType::Number,
        TokenType::Ne, TokenType::Number,
        TokenType::Gt, TokenType::Number,
        TokenType::Ge, TokenType::Number,
        TokenType::Lt, TokenType::Number,
        TokenType::Le, TokenType::Number,
        TokenType::Eof,
    ]);
});

it('tokenises boolean operators', function (): void {
    $tokens = new Lexer('a and b or not c')->tokenise();

    $types = array_map(static fn (Token $t): TokenType => $t->type, $tokens);
    expect($types)->toBe([
        TokenType::Identifier, TokenType::AndOp,
        TokenType::Identifier, TokenType::OrOp,
        TokenType::NotOp, TokenType::Identifier,
        TokenType::Eof,
    ]);
});

it('tokenises an @iot control-information annotation', function (): void {
    $tokens = new Lexer('@iot.id,name', '$select')->tokenise();

    expect($tokens[0]->type)->toBe(TokenType::Annotation);
    expect($tokens[0]->lexeme)->toBe('@iot.id');
    expect($tokens[1]->type)->toBe(TokenType::Comma);
    expect($tokens[2]->type)->toBe(TokenType::Identifier);
    expect($tokens[2]->lexeme)->toBe('name');
});

it('rejects a bare @ with no namespaced term', function (): void {
    expect(fn (): array => new Lexer('@iot', '$select')->tokenise())
        ->toThrow(function (ODataParseException $e): void {
            expect($e->target())->toBe('$select');
            expect($e->getMessage())->toContain('@');
        });
});

it('recognises keywords case-insensitively', function (): void {
    $tokens = new Lexer('name EQ TRUE OR FALSE AND null')->tokenise();

    $types = array_map(static fn (Token $t): TokenType => $t->type, $tokens);
    expect($types)->toBe([
        TokenType::Identifier, TokenType::Eq,
        TokenType::BoolTrue, TokenType::OrOp,
        TokenType::BoolFalse, TokenType::AndOp,
        TokenType::NullLit,
        TokenType::Eof,
    ]);
});

it('tokenises parens, comma and slash', function (): void {
    $tokens = new Lexer('(a,b)/c')->tokenise();

    $types = array_map(static fn (Token $t): TokenType => $t->type, $tokens);
    expect($types)->toBe([
        TokenType::LParen, TokenType::Identifier, TokenType::Comma,
        TokenType::Identifier, TokenType::RParen, TokenType::Slash,
        TokenType::Identifier, TokenType::Eof,
    ]);
});

it('parses a single-quoted string literal', function (): void {
    $tokens = new Lexer("'Pump 1'")->tokenise();

    expect($tokens[0]->type)->toBe(TokenType::String);
    expect($tokens[0]->lexeme)->toBe('Pump 1');
});

it('parses a string literal with doubled-quote escape', function (): void {
    $tokens = new Lexer("'O''Brien'")->tokenise();

    expect($tokens[0]->type)->toBe(TokenType::String);
    expect($tokens[0]->lexeme)->toBe("O'Brien");
});

it('parses integer and negative integer literals', function (): void {
    $tokens = new Lexer('42 -7')->tokenise();

    expect($tokens[0]->type)->toBe(TokenType::Number);
    expect($tokens[0]->lexeme)->toBe('42');
    expect($tokens[1]->type)->toBe(TokenType::Number);
    expect($tokens[1]->lexeme)->toBe('-7');
});

it('parses decimal literals with and without exponent', function (): void {
    $tokens = new Lexer('1.5 2.0e-3 4E+5')->tokenise();

    expect($tokens[0]->lexeme)->toBe('1.5');
    expect($tokens[1]->lexeme)->toBe('2.0e-3');
    expect($tokens[2]->lexeme)->toBe('4E+5');
});

it('parses datetime literals', function (): void {
    $tokens = new Lexer('2026-01-15T12:34:56Z')->tokenise();

    expect($tokens[0]->type)->toBe(TokenType::DateTime);
    expect($tokens[0]->lexeme)->toBe('2026-01-15T12:34:56Z');
});

it('parses datetime with fractional seconds and offset', function (): void {
    $tokens = new Lexer('2026-01-15T12:34:56.789+02:00')->tokenise();

    expect($tokens[0]->type)->toBe(TokenType::DateTime);
    expect($tokens[0]->lexeme)->toBe('2026-01-15T12:34:56.789+02:00');
});

it('parses a date-only datetime literal', function (): void {
    $tokens = new Lexer('2026-01-15')->tokenise();

    expect($tokens[0]->type)->toBe(TokenType::DateTime);
    expect($tokens[0]->lexeme)->toBe('2026-01-15');
});

it('tracks 1-based column positions', function (): void {
    $tokens = new Lexer("name eq 'x'")->tokenise();

    expect($tokens[0]->position)->toBe(1);
    expect($tokens[1]->position)->toBe(6);
    expect($tokens[2]->position)->toBe(9);
});

it('rejects an unterminated string', function (): void {
    expect(fn (): array => new Lexer("name eq 'unfinished")->tokenise())
        ->toThrow(ODataParseException::class);
});

it('rejects an unexpected character', function (): void {
    expect(fn (): array => new Lexer('a @ b')->tokenise())
        ->toThrow(ODataParseException::class);
});

it('rejects a decimal with no digits after the dot', function (): void {
    expect(fn (): array => new Lexer('1.x')->tokenise())
        ->toThrow(ODataParseException::class);
});

it('rejects an exponent with no digits', function (): void {
    expect(fn (): array => new Lexer('1.5ex')->tokenise())
        ->toThrow(ODataParseException::class);
});

it('rejects a malformed datetime', function (): void {
    expect(fn (): array => new Lexer('2026-01-XX')->tokenise())
        ->toThrow(ODataParseException::class);
});

it('skips whitespace consistently', function (): void {
    $tokens = new Lexer('   name   eq   1   ')->tokenise();

    $types = array_map(static fn (Token $t): TokenType => $t->type, $tokens);
    expect($types)->toBe([TokenType::Identifier, TokenType::Eq, TokenType::Number, TokenType::Eof]);
});

it('emits a final EOF token', function (): void {
    $tokens = new Lexer('')->tokenise();

    expect($tokens)->toHaveCount(1);
    expect($tokens[0]->type)->toBe(TokenType::Eof);
});

it('rejects datetime missing time component digits', function (): void {
    expect(fn (): array => new Lexer('2026-01-15T1')->tokenise())
        ->toThrow(ODataParseException::class);
});

it('rejects datetime with empty fractional seconds', function (): void {
    expect(fn (): array => new Lexer('2026-01-15T12:00:00.Z')->tokenise())
        ->toThrow(ODataParseException::class);
});

it('parses datetime with space separator', function (): void {
    $tokens = new Lexer('2026-01-15 12:34:56Z')->tokenise();

    expect($tokens[0]->type)->toBe(TokenType::DateTime);
});

it('tokenises the $expand inner-option syntax (Semicolon, Equals, DollarIdentifier)', function (): void {
    // STA-010b — verify the three new token classes the `$expand` grammar
    // needs: `;` for option separator, `=` for option assignment, and
    // `$<name>` for the inner-option keyword.
    $tokens = new Lexer('$top=10;$filter=name eq 1')->tokenise();

    $types = array_map(static fn (Token $t): TokenType => $t->type, $tokens);
    expect($types)->toBe([
        TokenType::DollarIdentifier, TokenType::Equals, TokenType::Number,
        TokenType::Semicolon,
        TokenType::DollarIdentifier, TokenType::Equals,
        TokenType::Identifier, TokenType::Eq, TokenType::Number,
        TokenType::Eof,
    ]);
});

it('rejects a bare $ with no identifier', function (): void {
    expect(fn (): array => new Lexer('$=')->tokenise())
        ->toThrow(ODataParseException::class);
});

it('rejects a solitary minus sign', function (): void {
    expect(fn (): array => new Lexer('a eq -')->tokenise())
        ->toThrow(ODataParseException::class);
});

it('attributes the OGC envelope target to the threaded option (STA-010c)', function (): void {
    // Pre-STA-010c the Lexer always threw `forFilter(...)` regardless of
    // which option drove tokenisation. After STA-010c the target is
    // threaded through the constructor; verify a lex error inside a
    // `$select` lex pass carries `target: $select`.
    try {
        new Lexer('a @ b', target: '$select')->tokenise();
        throw new RuntimeException('expected ODataParseException');
    } catch (ODataParseException $e) {
        expect($e->target())->toBe('$select');
    }
});
