<!-- SPDX-License-Identifier: Apache-2.0 -->
# Quality Gates

The gates every change must clear. CI (`.github/workflows/ci.yml`) enforces
them on PHP 8.4 against a real Postgres + TimescaleDB + PostGIS instance.

## Gate 1 — Coding style
`composer lint` — `vendor/bin/pint --test`. No style drift.

## Gate 2 — Static analysis
`composer stan` — `phpstan --level=max` with Larastan and the committed
`phpstan-baseline.neon`. Level max, no new baseline entries without
justification.

## Gate 3 — Conformance
`php artisan sta:conformance --server=<url> [--update-matrix]` drives the OGC
conformance scenarios against a running deployment and writes an HTML report
under `docs/conformance/`. `--update-matrix` rewrites the *Latest run* +
*Result* columns of the matrix in [`OGC-COMPLIANCE.md`](OGC-COMPLIANCE.md).
The rollup fails (exit 1) if any scenario fails.

## Gate 4 — OpenAPI sync
`php artisan sta:openapi:verify` fails when the committed OpenAPI document
drifts from the routes/resources; `sta:openapi:generate` regenerates it. Keeps
the published spec honest against the code.

## Gate 5 — Tests
`composer test` — Pest with coverage (`--min=85`). Feature tests run against
the real database; no SQLite mocks.
