<?php

declare(strict_types=1);
// SPDX-License-Identifier: Apache-2.0

namespace Collaborall\TestbedSensordataServer\Services\ODataParser;

use Collaborall\TestbedSensordataServer\Exceptions\ODataParseException;

/**
 * Tokenises an OData `$filter` value string into a {@see Token} stream.
 *
 * Spec reference: OGC 15-078r6 § 9.3.3.1 (lexical grammar). Recognises the
 * v1 surface defined in ADR-0013: comparison operators, boolean operators,
 * parentheses, comma, slash (for property paths), single-quoted strings,
 * unsigned numbers (integer and decimal), ISO 8601 datetimes, and the three
 * literal keywords `true` / `false` / `null`. The STA-010 spatial follow-up
 * also recognises geospatial function names (`geo.intersects`, `st_within`,
 * `st_intersects`, `geo.distance`) and the OData `geography'...'` /
 * `geometry'...'` literal (OGC 15-078r6 § 9.3.3.5).
 *
 * Positions are 1-based and refer to the column inside the original
 * `$filter` value — the lexer is the canonical source of position info for
 * error messages emitted further down the pipeline.
 */
final class Lexer
{
    /**
     * @var array<string, TokenType>
     */
    private const array KEYWORDS = [
        'eq' => TokenType::Eq,
        'ne' => TokenType::Ne,
        'gt' => TokenType::Gt,
        'ge' => TokenType::Ge,
        'lt' => TokenType::Lt,
        'le' => TokenType::Le,
        'and' => TokenType::AndOp,
        'or' => TokenType::OrOp,
        'not' => TokenType::NotOp,
        'true' => TokenType::BoolTrue,
        'false' => TokenType::BoolFalse,
        'null' => TokenType::NullLit,
    ];

    private int $pos = 0;

    private readonly int $length;

    /**
     * Which OData query option drives this lex pass. Threaded into every
     * `ODataParseException::forOption(...)` call so the OGC error envelope's
     * `target` field correctly attributes a lex error to `$select` /
     * `$orderby` / `$expand` rather than always to `$filter`. STA-010c
     * carryover; see ADR-0013 Subsequent Revisions.
     *
     * Defaults to `$filter` for backward compatibility with the STA-010a
     * `Parser::parse()` entry point that drives the top-level filter pipeline.
     */
    public function __construct(
        private readonly string $input,
        private readonly string $target = '$filter',
    ) {
        $this->length = strlen($input);
    }

    /**
     * @return list<Token>
     */
    public function tokenise(): array
    {
        $tokens = [];

        while ($this->pos < $this->length) {
            $char = $this->input[$this->pos];

            if (ctype_space($char)) {
                $this->pos++;

                continue;
            }

            if ($char === '(') {
                $tokens[] = new Token(TokenType::LParen, '(', $this->column());
                $this->pos++;

                continue;
            }

            if ($char === ')') {
                $tokens[] = new Token(TokenType::RParen, ')', $this->column());
                $this->pos++;

                continue;
            }

            if ($char === ',') {
                $tokens[] = new Token(TokenType::Comma, ',', $this->column());
                $this->pos++;

                continue;
            }

            if ($char === ';') {
                $tokens[] = new Token(TokenType::Semicolon, ';', $this->column());
                $this->pos++;

                continue;
            }

            if ($char === '/') {
                $tokens[] = new Token(TokenType::Slash, '/', $this->column());
                $this->pos++;

                continue;
            }

            if ($char === '=') {
                $tokens[] = new Token(TokenType::Equals, '=', $this->column());
                $this->pos++;

                continue;
            }

            if ($char === '$') {
                $tokens[] = $this->readDollarIdentifier();

                continue;
            }

            if ($char === '@') {
                $tokens[] = $this->readAnnotation();

                continue;
            }

            if ($char === "'") {
                $tokens[] = $this->readString();

                continue;
            }

            if ($char === '-' || ctype_digit($char)) {
                $tokens[] = $this->readNumberOrDateTime();

                continue;
            }

            if (ctype_alpha($char) || $char === '_') {
                $tokens[] = $this->readIdentifierOrKeyword();

                continue;
            }

            throw ODataParseException::forOption($this->target,
                "unexpected character '{$char}'",
                position: $this->column(),
            );
        }

        $tokens[] = new Token(TokenType::Eof, '', $this->column());

        return $tokens;
    }

    /**
     * OData single-quoted strings escape an embedded quote by doubling it
     * (`'O''Brien'` → `O'Brien`). Per OGC 15-078r6 § 9.3.3.1 + OData v4 ABNF.
     */
    private function readString(): Token
    {
        $start = $this->pos;
        $startCol = $this->column();
        $this->pos++; // consume opening '

        $value = '';
        while ($this->pos < $this->length) {
            $char = $this->input[$this->pos];

            if ($char === "'") {
                // Doubled quote = embedded single quote.
                if ($this->pos + 1 < $this->length && $this->input[$this->pos + 1] === "'") {
                    $value .= "'";
                    $this->pos += 2;

                    continue;
                }

                $this->pos++; // consume closing '

                return new Token(TokenType::String, $value, $startCol);
            }

            $value .= $char;
            $this->pos++;
        }

        throw ODataParseException::forOption($this->target,
            'unterminated string literal',
            position: $startCol + ($this->pos - $start),
        );
    }

    /**
     * Reads either a signed/unsigned number or an ISO 8601 datetime.
     *
     * The lexer disambiguates by peeking after the integer head: a `T` or
     * `-`-separator-after-four-digits flips the scan into datetime mode and
     * the result token type changes to `DateTime`. Anything else stays a
     * number (integer or decimal).
     */
    private function readNumberOrDateTime(): Token
    {
        $start = $this->pos;
        $startCol = $this->column();

        if ($this->input[$this->pos] === '-') {
            $this->pos++;
        }

        while ($this->pos < $this->length && ctype_digit($this->input[$this->pos])) {
            $this->pos++;
        }

        // Check for ISO 8601 datetime: YYYY-MM-DD or YYYY-MM-DDTHH:MM:SSZ.
        // The four-digit head is already consumed; a `-` at the current
        // position with two-digit + `-` + two-digit + (optional T...) means
        // datetime. Otherwise this is a number.
        if (
            $this->pos < $this->length
            && $this->input[$this->pos] === '-'
            && $this->pos - $start === 4
        ) {
            return $this->finishDateTime($start, $startCol);
        }

        if ($this->pos < $this->length && $this->input[$this->pos] === '.') {
            $this->pos++;
            $digitsAfterDot = 0;
            while ($this->pos < $this->length && ctype_digit($this->input[$this->pos])) {
                $this->pos++;
                $digitsAfterDot++;
            }
            if ($digitsAfterDot === 0) {
                throw ODataParseException::forOption($this->target,
                    'expected digits after decimal point',
                    position: $startCol + ($this->pos - $start),
                );
            }
        }

        // Optional scientific notation: 1.5e-3, 2E+5, etc.
        if ($this->pos < $this->length && ($this->input[$this->pos] === 'e' || $this->input[$this->pos] === 'E')) {
            $this->pos++;
            if ($this->pos < $this->length && ($this->input[$this->pos] === '+' || $this->input[$this->pos] === '-')) {
                $this->pos++;
            }
            $expDigits = 0;
            while ($this->pos < $this->length && ctype_digit($this->input[$this->pos])) {
                $this->pos++;
                $expDigits++;
            }
            if ($expDigits === 0) {
                throw ODataParseException::forOption($this->target,
                    'expected digits in number exponent',
                    position: $startCol + ($this->pos - $start),
                );
            }
        }

        $lexeme = substr($this->input, $start, $this->pos - $start);

        // A solitary '-' that did not lead into digits is not a number.
        if ($lexeme === '-' || $lexeme === '') {
            throw ODataParseException::forOption($this->target,
                'expected number',
                position: $startCol,
            );
        }

        return new Token(TokenType::Number, $lexeme, $startCol);
    }

    private function finishDateTime(int $start, int $startCol): Token
    {
        // Pattern: YYYY-MM-DD ( [T ] HH:MM:SS ( . ddd )? ( Z | [+-]HH:MM )? )?
        // The four-digit year is already consumed by the caller.
        $this->scanDateTimeBody($start, $startCol);

        $lexeme = substr($this->input, $start, $this->pos - $start);

        // OGC 15-078r6 § 8.2.7 — phenomenonTime may be an ISO 8601 TimeInterval
        // literal written `<start>/<end>`. We persist an interval's start
        // instant (ADR-0011), so in `$filter` we match on that start: consume
        // and discard the `/<end>` and return the start as the DateTime token.
        if ($this->pos < $this->length && $this->input[$this->pos] === '/') {
            $this->pos++;
            $this->expectDigits(4, $startCol); // end year
            $this->scanDateTimeBody($start, $startCol);
        }

        return new Token(TokenType::DateTime, $lexeme, $startCol);
    }

    /**
     * Scan an ISO 8601 datetime body — `-MM-DD ( [T ] HH:MM:SS ( . ddd )?
     * ( Z | [+-]HH:MM )? )?` — starting immediately after the four-digit year,
     * advancing `$this->pos`. Shared by the interval start and end instants.
     */
    private function scanDateTimeBody(int $start, int $startCol): void
    {
        $this->expectChar('-', $startCol);
        $this->expectDigits(2, $startCol);
        $this->expectChar('-', $startCol);
        $this->expectDigits(2, $startCol);

        if ($this->pos < $this->length && ($this->input[$this->pos] === 'T' || $this->input[$this->pos] === ' ')) {
            $this->pos++;
            $this->expectDigits(2, $startCol);
            $this->expectChar(':', $startCol);
            $this->expectDigits(2, $startCol);
            $this->expectChar(':', $startCol);
            $this->expectDigits(2, $startCol);

            if ($this->pos < $this->length && $this->input[$this->pos] === '.') {
                $this->pos++;
                $fractional = 0;
                while ($this->pos < $this->length && ctype_digit($this->input[$this->pos])) {
                    $this->pos++;
                    $fractional++;
                }
                if ($fractional === 0) {
                    throw ODataParseException::forOption($this->target,
                        'expected digits in datetime fractional seconds',
                        position: $startCol + ($this->pos - $start),
                    );
                }
            }

            if ($this->pos < $this->length && $this->input[$this->pos] === 'Z') {
                $this->pos++;
            } elseif ($this->pos < $this->length && ($this->input[$this->pos] === '+' || $this->input[$this->pos] === '-')) {
                $this->pos++;
                $this->expectDigits(2, $startCol);
                $this->expectChar(':', $startCol);
                $this->expectDigits(2, $startCol);
            }
        }
    }

    private function expectChar(string $expected, int $anchorCol): void
    {
        if ($this->pos >= $this->length || $this->input[$this->pos] !== $expected) {
            throw ODataParseException::forOption($this->target,
                "expected '{$expected}' in datetime literal",
                position: $anchorCol,
            );
        }
        $this->pos++;
    }

    private function expectDigits(int $count, int $anchorCol): void
    {
        for ($i = 0; $i < $count; $i++) {
            if ($this->pos >= $this->length || ! ctype_digit($this->input[$this->pos])) {
                throw ODataParseException::forOption($this->target,
                    "expected {$count} digits in datetime literal",
                    position: $anchorCol,
                );
            }
            $this->pos++;
        }
    }

    /**
     * Read a `$`-prefixed inner-option identifier (e.g. `$filter`, `$top`).
     * STA-010b — these appear only inside the parenthesised options of an
     * `$expand` item. The lexer is context-free: it always recognises the
     * shape; the parser rejects misplaced dollar-identifiers.
     */
    private function readDollarIdentifier(): Token
    {
        $startCol = $this->column();
        $this->pos++; // consume '$'

        $start = $this->pos;
        while ($this->pos < $this->length) {
            $char = $this->input[$this->pos];
            if (! ctype_alpha($char) && $char !== '_') {
                break;
            }
            $this->pos++;
        }

        if ($this->pos === $start) {
            throw ODataParseException::forOption($this->target,
                "expected option name after '$'",
                position: $startCol,
            );
        }

        $name = '$'.substr($this->input, $start, $this->pos - $start);

        return new Token(TokenType::DollarIdentifier, $name, $startCol);
    }

    /**
     * Read an `@`-prefixed control-information annotation (`@iot.id`,
     * `@iot.selfLink`). STA-010c — these are the only annotations a client
     * may name in `$select`. The lexer is context-free: it recognises the
     * `@namespace.term` shape and leaves it to the parser to accept the
     * token only where the grammar permits one. The embedded `.` is part of
     * the lexeme (it separates the `iot` namespace from the term) — unlike
     * the standalone `.` the number reader consumes as a decimal point.
     */
    private function readAnnotation(): Token
    {
        $startCol = $this->column();
        $this->pos++; // consume '@'

        $start = $this->pos;
        while ($this->pos < $this->length) {
            $char = $this->input[$this->pos];
            if (! ctype_alnum($char) && $char !== '_' && $char !== '.') {
                break;
            }
            $this->pos++;
        }

        $body = substr($this->input, $start, $this->pos - $start);

        // A bare `@` (or `@` followed by no namespaced term) is never a valid
        // annotation. Requiring the `namespace.term` shape here keeps the
        // parser's accept rule a simple token-type check.
        if ($body === '' || ! str_contains($body, '.')) {
            throw ODataParseException::forOption($this->target,
                "expected a namespaced annotation after '@' (e.g. @iot.id)",
                position: $startCol,
            );
        }

        return new Token(TokenType::Annotation, '@'.$body, $startCol);
    }

    /**
     * The geospatial `$filter` functions this server recognises. STA-010
     * follow-up (OGC 15-078r6 § 9.3.3.5). Keys are the canonical lower-cased
     * names; the lexer emits a {@see TokenType::FunctionName} token only when
     * one is immediately followed by `(`. The `geo.*` names carry an embedded
     * dot that the identifier reader consumes only in this position.
     *
     * @var list<string>
     */
    private const array GEO_FUNCTIONS = [
        'geo.intersects',
        'geo.distance',
        'st_intersects',
        'st_within',
    ];

    /**
     * The built-in string-predicate `$filter` functions this server
     * recognises (OGC 15-078r6 § 9.3.3.5.1). Like {@see self::GEO_FUNCTIONS},
     * a bare identifier only lexes as a {@see TokenType::FunctionName} when it
     * appears in this list immediately followed by `(`; otherwise it stays a
     * plain identifier so the words remain usable as property names.
     *
     * @var list<string>
     */
    private const array STRING_FUNCTIONS = [
        'substringof',
        'startswith',
        'endswith',
        'contains',
    ];

    private function readIdentifierOrKeyword(): Token
    {
        $start = $this->pos;
        $startCol = $this->column();

        while ($this->pos < $this->length) {
            $char = $this->input[$this->pos];
            if (! ctype_alnum($char) && $char !== '_') {
                break;
            }
            $this->pos++;
        }

        $lexeme = substr($this->input, $start, $this->pos - $start);
        $lower = strtolower($lexeme);

        // STA-010 spatial follow-up — an OData geography/geometry literal is
        // spelled `geography'...'` / `geometry'...'`: the type prefix is
        // immediately followed (no space) by a single quote. Recognise it
        // only in that exact shape so the bare words stay usable as plain
        // identifiers everywhere else.
        if (($lower === 'geography' || $lower === 'geometry')
            && $this->pos < $this->length
            && $this->input[$this->pos] === "'"
        ) {
            return $this->readGeoLiteral($startCol, $lower);
        }

        // STA-010 spatial follow-up — the `geo.*` function namespace. The
        // reader stopped at the `.`; extend the lexeme across the dot and the
        // trailing term so `geo.intersects` / `geo.distance` tokenise as a
        // single function name. Only the recognised namespace triggers this,
        // so a stray `geo.foo` still funnels through the unknown-function
        // rejection in the parser rather than mis-lexing.
        if ($lower === 'geo'
            && $this->pos < $this->length
            && $this->input[$this->pos] === '.'
        ) {
            return $this->readDottedFunctionName($start, $startCol);
        }

        if (array_key_exists($lower, self::KEYWORDS)) {
            return new Token(self::KEYWORDS[$lower], $lexeme, $startCol);
        }

        // A bare identifier immediately followed by `(` is a function call
        // (e.g. `st_within(...)`, `substringof(...)`). Emit a FunctionName
        // token so the parser drives its function-call production; the parser
        // validates the name against the supported set and rejects unknown
        // ones with STA-400.
        if ($this->pos < $this->length
            && $this->input[$this->pos] === '('
            && (in_array($lower, self::GEO_FUNCTIONS, true) || in_array($lower, self::STRING_FUNCTIONS, true))
        ) {
            return new Token(TokenType::FunctionName, $lower, $startCol);
        }

        return new Token(TokenType::Identifier, $lexeme, $startCol);
    }

    /**
     * Finish reading a `geo.<term>` function name after the leading `geo`
     * segment. Consumes the `.` and the trailing identifier term.
     */
    private function readDottedFunctionName(int $start, int $startCol): Token
    {
        $this->pos++; // consume '.'

        $termStart = $this->pos;
        while ($this->pos < $this->length) {
            $char = $this->input[$this->pos];
            if (! ctype_alnum($char) && $char !== '_') {
                break;
            }
            $this->pos++;
        }

        if ($this->pos === $termStart) {
            throw ODataParseException::forOption($this->target,
                "expected a function name after 'geo.'",
                position: $startCol,
            );
        }

        $name = strtolower(substr($this->input, $start, $this->pos - $start));

        return new Token(TokenType::FunctionName, $name, $startCol);
    }

    /**
     * Read the body of a `geography'...'` / `geometry'...'` literal. The
     * caller has consumed the type prefix and left the cursor on the opening
     * quote. Uses the same doubled-quote escape rule as {@see readString}.
     * The emitted lexeme is the inner body (WKT, optionally `SRID=..;`
     * prefixed) with the prefix and quotes stripped; the parser validates and
     * normalises it into a {@see GeoLiteral}.
     */
    private function readGeoLiteral(int $startCol, string $type): Token
    {
        $bodyStart = $this->pos;
        $this->pos++; // consume opening '

        $value = '';
        while ($this->pos < $this->length) {
            $char = $this->input[$this->pos];

            if ($char === "'") {
                if ($this->pos + 1 < $this->length && $this->input[$this->pos + 1] === "'") {
                    $value .= "'";
                    $this->pos += 2;

                    continue;
                }

                $this->pos++; // consume closing '

                // The type (geography vs geometry) does not change how PostGIS
                // interprets the WKT — both go through ST_GeomFromEWKT — so we
                // keep only the body in the lexeme. The distinction is retained
                // here for a future revision that might reject geography WKT
                // with a Z coordinate, etc.
                unset($type);

                return new Token(TokenType::GeoLiteral, $value, $startCol);
            }

            $value .= $char;
            $this->pos++;
        }

        throw ODataParseException::forOption($this->target,
            'unterminated geography/geometry literal',
            position: $startCol + ($this->pos - $bodyStart),
        );
    }

    private function column(): int
    {
        // 1-based column for human-friendly error messages.
        return $this->pos + 1;
    }
}
