<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Exceptions;

use Throwable;

/**
 * HTTP 400 — OData query option could not be parsed.
 *
 * Raised by the parser (Lexer / Parser) and the visitor
 * (QueryBuilderVisitor) per RULES.md R5.3 — every malformed `$filter` (and
 * later `$expand` / `$select` / `$orderby`) returns STA-400 with a target
 * pointing at the offending query option and a message that names the
 * offending token plus its 1-based position inside the option's raw value.
 *
 * The exception inherits the OGC error-envelope rendering through
 * `StaExceptionRenderer` (RULES.md R4.4).
 */
final class ODataParseException extends StaException
{
    public static function forFilter(string $message, ?int $position = null, ?Throwable $previous = null): self
    {
        return self::make('$filter', $message, $position, $previous);
    }

    public static function forExpand(string $message, ?int $position = null, ?Throwable $previous = null): self
    {
        return self::make('$expand', $message, $position, $previous);
    }

    public static function forSelect(string $message, ?int $position = null, ?Throwable $previous = null): self
    {
        return self::make('$select', $message, $position, $previous);
    }

    public static function forOrderBy(string $message, ?int $position = null, ?Throwable $previous = null): self
    {
        return self::make('$orderby', $message, $position, $previous);
    }

    /**
     * Generic factory — accepts the target as a parameter so the Lexer can
     * surface its threaded target directly without a four-way switch at
     * every call site. The four typed factories above remain for the parser
     * + visitor + planner callers that already know their target at compile
     * time. STA-010c carryover from STA-010b: previously the lexer hard-
     * coded `forFilter` regardless of which option drove tokenisation, so a
     * `$select`/`$orderby` lex error mis-attributed the OGC envelope's
     * `target` to `$filter`. ADR-0013 Subsequent Revisions (STA-010c).
     */
    public static function forOption(string $target, string $message, ?int $position = null, ?Throwable $previous = null): self
    {
        return self::make($target, $message, $position, $previous);
    }

    private static function make(string $target, string $message, ?int $position, ?Throwable $previous): self
    {
        // reason: position is 1-based and refers to the column inside the
        // raw query option value. The lexer tracks positions during
        // tokenisation; the parser propagates them; the visitor emits a
        // synthetic position when it rejects a semantically-invalid AST
        // (e.g. an unknown property name).
        $suffix = $position !== null ? " at position {$position}" : '';

        return new self(
            message: "Invalid {$target} syntax: {$message}{$suffix}",
            errorCode: 'STA-400',
            httpStatus: 400,
            target: $target,
            previous: $previous,
        );
    }
}
