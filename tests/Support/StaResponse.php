<?php

declare(strict_types=1);

namespace Collaborall\TestbedSensordataServer\Tests\Support;

use Illuminate\Http\Response;
use Illuminate\Testing\Assert;
use Illuminate\Testing\TestResponse;

/**
 * Typed chokepoint over Laravel's `TestResponse::json(): mixed` so the
 * static analyser stops bleeding `mixed` into every assertion. The whole
 * test suite goes through this class; each accessor below carries the
 * single `mixed`->typed conversion + a structural assertion so failures
 * surface as descriptive PHPUnit messages instead of silent nulls.
 *
 * STA-021 cluster discipline (parallel to R5 SQL chokepoint):
 *
 * - `TestResponse::json(): mixed` cannot be re-typed at the Laravel
 *   surface; we must do it here once and the rest of `tests/` stays
 *   statically clean at PHPStan level max.
 * - `data_get()` collides with literal `.`-bearing OGC keys (`@iot.id`,
 *   `error.code`), so every accessor unwraps the raw decoded array and
 *   indexes it directly, never via `TestResponse::json($key)`.
 *
 * Pair: `sta($response)` global helper in `tests/Support/helpers.php`.
 *
 * @see lessons-learned/sta-server.md - STA-014 baseline cluster #1.
 */
final readonly class StaResponse
{
    /**
     * @param TestResponse<Response> $response
     */
    public function __construct(private TestResponse $response) {}

    /**
     * Decoded JSON body as a string-keyed array. Asserts the decoded
     * payload is an associative array shaped like an OGC envelope -
     * raises a descriptive failure otherwise so tests do not bleed
     * `null` into downstream assertions.
     *
     * @return array<string, mixed>
     */
    public function body(): array
    {
        $decoded = $this->response->json();

        Assert::assertIsArray(
            $decoded,
            'Expected the response body to be a JSON object, got a non-array value.'
        );

        /** @var array<array-key, mixed> $decoded */
        $stringKeyed = [];
        foreach ($decoded as $key => $value) {
            Assert::assertIsString(
                $key,
                'Expected the response body to be a string-keyed JSON object, found numeric key '.var_export($key, true).'.'
            );
            $stringKeyed[$key] = $value;
        }

        return $stringKeyed;
    }

    /**
     * `@iot.id` - OGC § 8.2 mandatory entity primary key. Asserts the
     * value is an integer (the spec types it as an "Integer", never a
     * string).
     */
    public function iotId(): int
    {
        $body = $this->body();
        Assert::assertArrayHasKey(
            '@iot.id',
            $body,
            'Response body is missing the OGC `@iot.id` key.'
        );
        Assert::assertIsInt(
            $body['@iot.id'],
            'OGC `@iot.id` must be an integer; got '.gettype($body['@iot.id']).'.'
        );

        return $body['@iot.id'];
    }

    /**
     * `@iot.selfLink` - OGC § 8.2 mandatory absolute URL pointing at
     * the entity's canonical resource path.
     */
    public function iotSelfLink(): string
    {
        $body = $this->body();
        Assert::assertArrayHasKey(
            '@iot.selfLink',
            $body,
            'Response body is missing the OGC `@iot.selfLink` key.'
        );
        Assert::assertIsString(
            $body['@iot.selfLink'],
            'OGC `@iot.selfLink` must be a string; got '.gettype($body['@iot.selfLink']).'.'
        );

        return $body['@iot.selfLink'];
    }

    /**
     * `@iot.count` - OGC § 9.3.2 mandatory on collection envelopes.
     */
    public function iotCount(): int
    {
        $body = $this->body();
        Assert::assertArrayHasKey(
            '@iot.count',
            $body,
            'Response body is missing the OGC `@iot.count` key - is this a collection envelope?'
        );
        Assert::assertIsInt(
            $body['@iot.count'],
            'OGC `@iot.count` must be an integer; got '.gettype($body['@iot.count']).'.'
        );

        return $body['@iot.count'];
    }

    /**
     * `@iot.nextLink` - OGC § 9.3.2 optional pagination link. Returns
     * null when the current page is the last one. When present, the
     * value must be a string URL.
     */
    public function iotNextLink(): ?string
    {
        $body = $this->body();
        if (! array_key_exists('@iot.nextLink', $body)) {
            return null;
        }
        Assert::assertIsString(
            $body['@iot.nextLink'],
            'OGC `@iot.nextLink` must be a string when present; got '.gettype($body['@iot.nextLink']).'.'
        );

        return $body['@iot.nextLink'];
    }

    /**
     * `value` - OGC § 9.3.2 mandatory list of entity payloads on every
     * collection envelope. Each item is a JSON object, exposed as a
     * string-keyed PHP array.
     *
     * @return list<array<string, mixed>>
     */
    public function value(): array
    {
        $body = $this->body();
        Assert::assertArrayHasKey(
            'value',
            $body,
            'Response body is missing the OGC `value` key - is this a collection envelope?'
        );
        Assert::assertIsArray(
            $body['value'],
            'OGC `value` must be a JSON array; got '.gettype($body['value']).'.'
        );

        $items = [];
        foreach ($body['value'] as $idx => $item) {
            Assert::assertIsArray(
                $item,
                'OGC `value['.$idx.']` must be a JSON object; got '.gettype($item).'.'
            );
            /** @var array<array-key, mixed> $item */
            $stringKeyed = [];
            foreach ($item as $key => $val) {
                Assert::assertIsString(
                    $key,
                    'OGC `value['.$idx.']` must be a string-keyed JSON object; found numeric key.'
                );
                $stringKeyed[$key] = $val;
            }
            $items[] = $stringKeyed;
        }

        return $items;
    }

    /**
     * Convenience for the OGC error envelope (`error.code`). The package
     * emits STA-NNN codes per `StaExceptionHandler`.
     */
    public function errorCode(): string
    {
        return $this->errorField('code');
    }

    /**
     * Convenience for the OGC error envelope (`error.target`). The
     * target is the offending entity path / option name (e.g.
     * `Things(999999)`, `$top`).
     */
    public function errorTarget(): string
    {
        return $this->errorField('target');
    }

    /**
     * Convenience for the OGC error envelope (`error.message`).
     */
    public function errorMessage(): string
    {
        return $this->errorField('message');
    }

    /**
     * Whether the OGC `error` envelope carries a `target` key. The renderer
     * drops the key when no target was supplied (e.g. generic 500), so this
     * is the spec-correct way to assert absence (STA-025).
     */
    public function errorHasTarget(): bool
    {
        $body = $this->body();
        Assert::assertArrayHasKey(
            'error',
            $body,
            'Response body is missing the OGC `error` envelope.'
        );
        Assert::assertIsArray(
            $body['error'],
            'OGC `error` envelope must be a JSON object; got '.gettype($body['error']).'.'
        );

        return array_key_exists('target', $body['error']);
    }

    private function errorField(string $field): string
    {
        $body = $this->body();
        Assert::assertArrayHasKey(
            'error',
            $body,
            'Response body is missing the OGC `error` envelope.'
        );
        Assert::assertIsArray(
            $body['error'],
            'OGC `error` envelope must be a JSON object; got '.gettype($body['error']).'.'
        );
        Assert::assertArrayHasKey(
            $field,
            $body['error'],
            'OGC error envelope is missing `'.$field.'`.'
        );
        Assert::assertIsString(
            $body['error'][$field],
            'OGC `error.'.$field.'` must be a string; got '.gettype($body['error'][$field]).'.'
        );

        return $body['error'][$field];
    }
}
