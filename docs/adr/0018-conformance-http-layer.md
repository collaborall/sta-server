# ADR-0018 — Conformance HTTP layer (`/v1.1/conformance/runs`)

Status: Accepted
Date: 2026-05-21
Ticket: STA-043
Supersedes: nothing — extends ADR-0016 (the CLI runner)

## Context

ADR-0016 introduced the `php artisan sta:conformance` CLI command that
drives every OGC Compliance Test Suite scenario against a running STA
server and writes a single-file HTML report to
`docs/conformance/YYYY-MM-DD-run.html`. The command is the supported
QA path: operators run it on the host machine and review the HTML or
the `OGC-COMPLIANCE.md` matrix it can update.

The Geonovum testbed portal (`sta-portal/`) needs the same data
without SSH access to every registered STA instance. The portal does
not call STA servers directly — it goes through an ant-backend
`ExternalHttpRequestEvent` trigger that issues HTTPS requests to the
host application URL where the package is mounted. From the portal's
perspective the gap is "I have an HTTP client and a token; let me
trigger a CTS run and read the result".

Spec §3 of `docs/management-api-spec.md` covers exactly this gap and
specifies four routes:

```
POST   /v1.1/conformance/runs                  → 202 + run id (sta.write)
GET    /v1.1/conformance/runs                  → list, newest-first  (sta.read)
GET    /v1.1/conformance/runs/{id}             → one run detail      (sta.read)
GET    /v1.1/conformance/runs/{id}/report.html → ADR-0016 HTML       (sta.read)
```

STA-043 implements all four. The CLI command and its tests stay
unchanged — the HTTP layer hangs alongside the CLI, not inside it.

## Decision

Five load-bearing decisions in this layer.

### D1 — HTTP wraps the CLI, does not replace it

The CLI is still the QA tool of choice for local development and for
host operators who want a console summary. The HTTP layer reuses the
same `ConformanceRunner::defaults()` factory and `ConformanceRunner::run()`
loop the CLI exercises, so a CTS run kicked off through HTTP produces
the same per-scenario results the CLI does. The only divergence is
where the side effects land: the CLI writes `OGC-COMPLIANCE.md` and
prints a console summary; the HTTP job writes a row to
`conformance_runs` and writes the HTML report to a UUID-suffixed
filename so concurrent runs do not collide.

The runner did not need a refactor — `defaults()` already takes the
two `StaClient` instances and the entity filter, and `run()` returns
a `list<ScenarioResult>`. The HTTP job instantiates the same way the
CLI does. The CLI's option-parsing, exit-code mapping, and console
rendering are not used by the job.

### D2 — Queued, not synchronous

A full CTS run touches every entity set and takes >30s on a healthy
local install (the production target is <60s for the testbed dataset).
Holding an HTTP request open for that long breaks behind any default
proxy / load balancer and would force the portal into per-request
timeouts that conflict with its general "everything is a quick API
call" model.

`POST /v1.1/conformance/runs` therefore returns `202 Accepted` with
the queued row's id, and the portal polls
`GET /v1.1/conformance/runs/{id}` for state transitions. Execution
runs in a Laravel queue job (`RunConformanceJob`). The host
application must run a queue worker for the job to be picked up; this
is a new operational requirement and is documented in INSTALL.md
step 10.

The job dispatches to a dedicated queue named `sta-conformance` (set
in the constructor via `onQueue('sta-conformance')`). Reason: a single
worker process with the default `database` driver will happily mix
package-driven conformance jobs and host-driven application jobs in
the same queue, and a slow conformance sweep would starve the host's
own jobs of throughput. A named queue lets the host operator run a
small dedicated worker for the conformance lane while keeping the
main worker for everything else — `php artisan queue:work --queue=default,sta-conformance`
covers both. Hosts that do not need this isolation can keep one
worker per queue.

### D3 — Dedicated `conformance_runs` table, not file-on-disk

The CLI writes a file per run and overwrites `OGC-COMPLIANCE.md` in
the working directory. A portal-driven flow needs:

1. **Listing** — "show me the last 20 runs" cannot scrape a directory.
2. **State** — "is run X still running" needs a state column, not
   a presence-of-file probe.
3. **Filtering** — operators want to filter by overall status
   (`pass`/`warn`/`fail`); without a column this would be an HTML
   scrape.
4. **Concurrency** — multiple operators might trigger runs nearly
   simultaneously; the CLI's `YYYY-MM-DD-run.html` filename collides
   on the same calendar day.

A small `conformance_runs` table on `pgsql_sta` answers all four:
UUID PK, status column, JSONB blobs for summary / scenarios /
oracle_diff, and a `report_path` pointer to the HTML file on disk.
The HTML file stays on disk (not in the DB) — JSONB-as-blob is fine
for the structured result envelope, but JSONB-as-megabytes-of-HTML
would bloat row size and slow list queries that scan recent rows.

Indexes:
- `(queued_at DESC)` — feeds the list endpoint's most-recent-first
  ordering.
- `(finished_at DESC)` — feeds the prune sweep's age filter.
- Partial index on `status` `WHERE status IN ('queued','running')` —
  keeps the "is anything in-flight?" probe cheap regardless of how
  many completed rows accumulate before the prune runs.

### D4 — UUID identifier, not auto-increment

The OGC entity ids are integers per spec §9.2.4, but the
conformance HTTP surface is non-OGC management API and has no spec
constraint. UUID was preferred for two reasons:

1. **Opacity** — a portal-visible identifier should not leak
   "how many runs has this server done since boot". UUIDs surface
   no such information.
2. **Distributed-safe** — if a future iteration mounts multiple STA
   packages behind the same host (already supported via per-tenant
   `pgsql_sta` connections), UUIDs keep the identifier space
   collision-free without a coordinated sequence allocator.

The trade-off is index size and the slightly larger URL — both
acceptable for a low-volume management table.

### D5 — HTML report served verbatim

The `report` action returns the same HTML the CLI writes. No
re-rendering, no per-call template engine. Reason: the report format
is the ADR-0016 deliverable; portal renders it inside an iframe;
re-rendering would diverge the HTTP-served version from the
disk-written version with no portal-side benefit. Content-Security-
Policy is set to permit Bootstrap loading from `cdn.jsdelivr.net`
(the only external resource the reporter references) and to deny
script execution — the report has no JS so this lockdown is safe
and rules out HTML-injection attacks on the report body should the
reporter ever surface user-supplied data.

## MANAGEMENT_DEGRADED_ROUTES design decision

STA-042 introduced `RouteIntrospector::MANAGEMENT_DEGRADED_ROUTES`
to mark management endpoints whose OpenAPI emits a 503 response in
addition to 200. The four conformance routes are **deliberately not**
on that list.

Reasoning: "degraded" is a Health-specific shape where the same
endpoint may return either `200 ok` or `503 degraded` with the same
body shape (only the status string and the optional `errors` array
differ). None of the conformance routes is structured that way:

| Route | Status codes | Why |
|---|---|---|
| `POST /conformance/runs` | 202 (queued), 400 (bad body), 403 (sta.write) | Always accepts or rejects; no degraded shape. |
| `GET /conformance/runs` | 200, 403 | List endpoint; nothing to degrade. |
| `GET /conformance/runs/{id}` | 200, 404, 403 | Detail endpoint; 404 is a separate shape (Error envelope). |
| `GET /conformance/runs/{id}/report.html` | 200 (text/html), 404 | Report download; 404 covers not-yet-completed. |

A 503 response would be semantically wrong here — failures bubble
through the package's existing exception renderer
(`UnexpectedException` → 500, `NotFoundException` → 404,
`ForbiddenException` → 403) in the OGC error envelope. The
`MANAGEMENT_DEGRADED_ROUTES` const stays one-entry (`Health`) and the
introspector grew a parallel `MANAGEMENT_OPERATIONS` map that lets
the four conformance routes declare their per-status response refs
directly without going through the degraded-route fork.

## Retention

Default retention is **30 days**. The portal renders ~one month of
history at a time so 30 days is a natural cut-off; configurable via
`--days=` on the prune command. The `sta:conformance:prune` artisan
command deletes terminal-state (`completed` / `failed`) rows older
than the threshold. In-flight rows (`queued` / `running`) are never
pruned — they have no `finished_at` yet and the operator deals with
genuinely hung jobs out of band.

The prune is wired into the package's `boot()` via Laravel's
`Schedule::command('sta:conformance:prune')->daily()` so hosts that
already run `php artisan schedule:work` get the sweep for free.
Hosts that don't run the scheduler still get a usable system; the
prune is purely a hygiene measure, not a correctness one.

## Consequences

- **New operational requirement.** Hosts must run a queue worker
  (`php artisan queue:work --queue=default,sta-conformance`) for
  conformance runs to execute. Documented in INSTALL.md step 10.
  Hosts that mount the package but never trigger a conformance run
  through HTTP are unaffected — they keep using the CLI.
- **New `pgsql_sta` table.** Increases the migration surface and
  the prune is the only mitigation against unbounded growth.
- **Report files accumulate** under `docs/conformance/` until the
  prune sweeps the row pointing at them. The prune deletes the row
  but does not delete the file — files survive the database delete
  so post-mortem analysis is still possible. Operators run
  `find docs/conformance -mtime +90 -delete` if disk pressure
  becomes a concern.
- **Tests now span feature + queue + scheduler surfaces.** The
  Feature suite covers HTTP behaviour with `Queue::fake()`; one
  dedicated test exercises the job synchronously (real
  `ConformanceRunner` with a faked `HttpFactory`) so the state
  machine + report writing is exercised end-to-end inside the test
  process.

## Alternatives considered

### Sync run via long-polling HTTP

Hold the HTTP request open through the entire CTS sweep, return
`200 OK` with the results when the run finishes. Rejected for D2
(timeout) reasons. Most CDNs and load balancers cap request duration
at 30s by default; the spec's own §3.3 mandates 202 + polling.

### Reuse the queue worker pattern from STA-041/042

STA-041 and STA-042 are synchronous read-only endpoints — no queue
involved. There is no pattern to reuse here. STA-043 is the first
ticket to add a queued job to the package; subsequent jobs (the
deferred MQTT bridge, batch insert workers if they materialise) can
reuse this lane.

### File-only storage with directory listing on the index endpoint

Tempting because the CLI already writes files; the index endpoint
could `glob` the conformance directory. Rejected: see D3. The
file-name carries no status information so the index endpoint
would need to parse every file to compute the response. Cheap on
five files; expensive at a hundred.

### Integer auto-increment id

Rejected for D4 reasons. A management table that operators see in
a UI should not double as a "number of runs since boot" counter.

## Risk register

| Risk | Mitigation |
|---|---|
| Queue worker not running on the host | INSTALL.md step 10 documents the requirement. Health endpoint exposes a `migrations` check but not a "queue worker present" check — left for STA-044 follow-up. |
| Long-running runs starve the queue | Dedicated `sta-conformance` queue name keeps host jobs on the default lane. |
| Old report files accumulate on disk | Documented operator runbook step; not automated to avoid deleting files an operator was reviewing. |
| HTML report XSS | Report writer is internal and escapes via `htmlspecialchars(ENT_QUOTES)`. CSP header blocks `script-src`, locking down any future drift. |
| Concurrent runs | UUID + per-run filename. Two concurrent runs land on two distinct rows + two distinct HTML files; the scenarios themselves run against the same target server, which is acceptable — the tests are read-only against entity collections. |

## References

- [`docs/management-api-spec.md`](../management-api-spec.md) §3
- [`docs/adr/0016-conformance-runner.md`](0016-conformance-runner.md) — CLI runner this layer wraps
- [`docs/adr/0019-health-endpoint.md`](0019-health-endpoint.md) — sibling management endpoint
- [`docs/adr/0020-stats-endpoint.md`](0020-stats-endpoint.md) — sibling management endpoint
- [`docs/integration/ant-backend/INSTALL.md`](../integration/ant-backend/INSTALL.md) — step 10 documents the queue worker requirement
