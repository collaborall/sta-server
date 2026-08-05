<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

/**
 * Token classes recognised by the OData `$filter` lexer.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.1 — the supported operator and
 * literal surface for v1 (ADR-0013). Function calls are partially supported:
 * the STA-010 follow-up added the geospatial subset (`geo.intersects`,
 * `st_within`, `st_intersects`, `geo.distance`) plus the OData
 * `geography'...'` / `geometry'...'` literal (see the `FunctionName` and
 * `GeoLiteral` cases below). The string-manipulation / arithmetic function
 * families (`startswith`, `substringof`, `year()`, …) remain in the "Would"
 * pile per MOSCOW.md.
 */
enum TokenType: string
{
    case Identifier = 'identifier';
    // STA-010c (nested $select) — the OGC/OData control-information
    // annotations a client may name in `$select`: `@iot.id` and
    // `@iot.selfLink` (OGC 15-078r6 § 9.2.1). They start with `@` and carry
    // an embedded `.` separating the `iot` namespace from the term, so the
    // generic identifier reader cannot tokenise them. The lexer is
    // context-free: it always recognises the shape; the parser only accepts
    // an annotation where the grammar allows one (inside `$select`).
    case Annotation = 'annotation';
    // STA-010b — `$top`, `$skip`, `$count`, `$filter`, `$expand`, `$select`,
    // `$orderby` appear inside the parenthesised options of an `$expand` item
    // (e.g. `Datastreams($filter=name eq 'X';$top=10)`). They start with `$`
    // and can only appear at the head of an inner option. Outside that
    // context the lexer never emits this token — top-level `$filter=...`
    // values come in as the value of an HTTP query parameter, so the leading
    // `$` lives on the parameter name, not on the value bytes the lexer sees.
    case DollarIdentifier = 'dollar_identifier';
    // STA-010b — `=` is the assignment marker inside expand options
    // (`$filter=...`, `$top=10`, etc.). It is not used anywhere in the
    // `$filter` boolean grammar — the comparison operators are word tokens
    // (`eq`, `ne`, ...). Emitting it as its own token keeps the parser's
    // state machine readable.
    case Equals = 'equals';
    case String = 'string';
    case Number = 'number';
    case DateTime = 'datetime';
    // STA-010 spatial follow-up — a `$filter` function-call name. The lexer
    // emits this (instead of a plain Identifier) when an identifier is
    // immediately followed by `(`, so the parser can drive a function-call
    // production. The lexeme is the canonical lower-cased name (e.g.
    // `geo.intersects`, `st_within`); the parser rejects any name not in the
    // supported geospatial set with STA-400. The embedded `.` in the
    // `geo.*` names is part of the lexeme — the identifier reader handles it
    // only in the function-name position (never for property paths).
    case FunctionName = 'function_name';
    // STA-010 spatial follow-up — an OData geography/geometry literal:
    // `geography'SRID=4326;POINT(4.9 52.3)'`, `geography'POINT(...)'` or
    // `geometry'...'`. The lexeme is the inner body (the WKT, optionally
    // SRID-qualified) with the `geography`/`geometry` prefix and the quotes
    // stripped. Recognised only when `geography`/`geometry` is immediately
    // followed by a single quote, so the bare words remain usable as plain
    // identifiers elsewhere.
    case GeoLiteral = 'geo_literal';
    case Eq = 'eq';
    case Ne = 'ne';
    case Gt = 'gt';
    case Ge = 'ge';
    case Lt = 'lt';
    case Le = 'le';
    case AndOp = 'and';
    case OrOp = 'or';
    case NotOp = 'not';
    case BoolTrue = 'true';
    case BoolFalse = 'false';
    case NullLit = 'null';
    case LParen = 'lparen';
    case RParen = 'rparen';
    case Slash = 'slash';
    case Comma = 'comma';
    // STA-010b — OData v4 uses `;` as the inner-option separator inside an
    // `$expand=Foo($filter=...;$top=10)` parenthesised group. The Lexer emits
    // it as its own token so the Parser can switch grammar contexts cleanly
    // (commas separate sibling expand items, semicolons separate inner
    // options of the SAME expand item).
    case Semicolon = 'semicolon';
    case Eof = 'eof';
}
