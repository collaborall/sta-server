<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * STA-017 — bidirectional contract for the controller findOrFail helpers:
 *
 * 1. A missing primary key resolves to STA-404 with the OGC envelope.
 * 2. A genuine DB fault during the same lookup MUST NOT be silently
 *    rewritten to 404. The earlier `try { ... } catch (Throwable) { 404 }`
 *    pattern masked outages as "not found" — see the epic for the operator-
 *    signal-loss rationale. After STA-017 the helpers drop the try/catch,
 *    so the exception bubbles to Laravel's default handler and surfaces as
 *    HTTP 500.
 *
 * The not-found path is asserted via the same route as the production
 * pattern; the DB-error path is asserted by rebinding the connection to a
 * closed port between the migration run and the request.
 */

beforeEach(function (): void {
    if (! extension_loaded('pdo_pgsql')) {
        $this->markTestSkipped('pdo_pgsql PHP extension is required for this integration test.');
    }

    $this->artisan('migrate', ['--database' => 'pgsql_sta'])->run();
    DB::connection('pgsql_sta')->statement('TRUNCATE datastreams, historical_location_locations, historical_locations, thing_locations, things RESTART IDENTITY CASCADE');

    config()->set('sensorthings.links.base_url', 'http://localhost/v1.1');
});

it('returns STA-404 with the OGC envelope when the primary key does not exist', function (): void {
    $response = $this->getJson('/v1.1/Things(999999)');

    $response->assertStatus(404);

    expect(sta($response)->errorCode())->toBe('STA-404');
    expect(sta($response)->errorTarget())->toBe('Things(999999)');
})->group('integration');

it('surfaces a DB-layer fault as HTTP 500 with the OGC envelope', function (): void {
    // reason: STA-017 — the regression the catch(Throwable) introduced was
    // masking outages as "not found". We reproduce a DB fault by purging
    // the pgsql_sta connection mid-test and re-binding its config to a
    // closed TCP port. The Eloquent `find()` then throws a PDOException
    // at connect time. STA-025 extended the package's renderable layer to
    // wrap non-StaException Throwables into the OGC envelope so the 500
    // response carries the same shape as every other error code.
    config()->set('app.debug', false);
    DB::purge('pgsql_sta');
    config()->set('database.connections.pgsql_sta.host', '127.0.0.1');
    config()->set('database.connections.pgsql_sta.port', 1);

    $response = $this->getJson('/v1.1/Things(1)');

    expect($response->status())->toBe(500);
    expect($response->status())->not->toBe(404);
    expect(sta($response)->errorCode())->toBe('STA-500-UNEXPECTED');
    expect(sta($response)->errorMessage())->toBe('An unexpected server error occurred.');
    // target is omitted on the generic 500 path (no specific field).
    expect(sta($response)->errorHasTarget())->toBeFalse();
})->group('integration');

it('renders a framework route miss under /v1.1 through the OGC envelope', function (): void {
    // An unrouted path raises a framework Not/MethodNot HTTP exception
    // (never a package StaException). The renderer must still emit the OGC
    // envelope with the `STA-{status}` code, not Laravel's `{"message": ...}`.
    $response = $this->getJson('/v1.1/12345');

    $status = $response->status();
    expect($status)->toBeIn([404, 405]);
    expect(sta($response)->errorCode())->toBe('STA-'.$status);
    $body = sta($response)->body();
    expect($body)->toHaveKey('error');
    expect($body)->not->toHaveKey('message');
})->group('integration');

it('renders a 405 wrong-verb under /v1.1 through the OGC envelope', function (): void {
    // DELETE on the collection root is not a routed verb — the router
    // raises MethodNotAllowedHttpException (405).
    $response = $this->deleteJson('/v1.1/Things');

    $response->assertStatus(405);
    expect(sta($response)->errorCode())->toBe('STA-405');
    $body = sta($response)->body();
    expect($body)->toHaveKey('error');
    expect($body)->not->toHaveKey('message');
})->group('integration');

it('includes the triggering class and location in the message when APP_DEBUG is true', function (): void {
    // reason: STA-025 — operator-facing detail flips on with APP_DEBUG=true
    // so staging and local instances surface the triggering exception class
    // + message + file:line. Stack traces are deliberately omitted (they
    // would leak internal paths and code structure to clients).
    config()->set('app.debug', true);
    DB::purge('pgsql_sta');
    config()->set('database.connections.pgsql_sta.host', '127.0.0.1');
    config()->set('database.connections.pgsql_sta.port', 1);

    $response = $this->getJson('/v1.1/Things(1)');

    expect($response->status())->toBe(500);
    expect(sta($response)->errorCode())->toBe('STA-500-UNEXPECTED');

    // Debug message embeds the exception class FQN, its message and the
    // source file:line so operators can correlate against the codebase.
    // Eloquent wraps the PDO connect-time failure into a QueryException,
    // so the wrapper class FQN is what shows up in the envelope.
    $message = sta($response)->errorMessage();
    expect($message)->toContain(QueryException::class);
    expect($message)->toContain('Connection refused');
    expect($message)->toMatch('/\\(at .+:\\d+\\)$/');
    expect($message)->not->toContain('Stack trace');
    expect(sta($response)->errorHasTarget())->toBeFalse();
})->group('integration');
