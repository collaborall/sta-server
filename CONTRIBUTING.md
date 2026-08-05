# Contributing to testbed-sensordata-server

This is a production-grade deliverable for the Geonovum Testbed Sensordata 2026 tender. Contributions are welcome — please read this guide first, and open an issue before starting any non-trivial change so we can discuss scope and design.

## License

The package is released under the **Apache-2.0** license. By submitting a pull request you agree to license your contribution under the same terms.

### License hygiene (load-bearing)

This implementation is written **from the OGC 15-078r6 specification**, not from existing open-source servers. The FROST-Server reference implementations (`FROST-Server`, `FROST-Server-PLUS`) are licensed under **LGPL v3**. Do **not** copy code, JSON response strings, error messages, or test fixtures from FROST. They may be used as a behavioural oracle at runtime only — read the spec, observe FROST's responses if behaviour is ambiguous, then write fresh code.

## Workflow

- **Branch naming:** `STA-NNN-short-description` (kebab-case). Base off `develop` once it exists; until then, base off `main`.
- **Commits:** [Conventional Commits](https://www.conventionalcommits.org/). Subject ≤ 72 characters. The body explains **why**, not what. Ticket reference (`Resolves STA-NN`) in the footer when applicable.
- **No force-push** to `develop`, `main`, `master`, or `uat`. Feature branches only.
- **No merging your own PR.** Production-affecting changes require a review verdict of `Approve` (not `Approve with remarks`).
- **Pull requests** must link the OGC 15-078r6 section(s) they implement and update the conformance matrix in `OGC-COMPLIANCE.md` where relevant.

## Quality gates (run locally before opening a PR)

```bash
composer install
vendor/bin/pint --test
vendor/bin/phpstan analyse --level=max
vendor/bin/rector --dry-run
docker compose up -d
vendor/bin/pest --coverage --min=85
```

All of these must be green:

- **Pint** — formatting (`laravel` preset with strict types).
- **PHPStan** — level max, no unjustified `@phpstan-ignore-*`.
- **Rector** — dry-run clean.
- **Pest** — runs against a real PostgreSQL 16 + TimescaleDB + PostGIS instance (the `docker-compose.yml` provisions one). No SQLite mocks for STA logic.
- **Coverage** — ≥85% line coverage on `src/`. Relaxed to ≥70% during the STA-001 bootstrap phase; restored to 85% from STA-002 onward.

CI mirrors the same gates and additionally enforces an OpenAPI sync check and a `composer audit`.

## Spec adherence

- JSON keys are PascalCase per the OGC spec — never camelCase or snake_case.
- URLs follow OGC patterns (e.g. `/v1.1/Things(1)/Datastreams`), not query-string ids.
- Error responses use the OGC error envelope (`StaExceptionRenderer`), not Laravel's default `{message, errors}` shape.
- `@iot.selfLink`, `@iot.id`, `@iot.count`, `@iot.nextLink`, `@iot.navigationLink` are mandatory and spelled exactly as in the spec.

If the OGC spec is ambiguous, prefer the spec, observe FROST's runtime behaviour for guidance, and document the resolution in a new `docs/adr/NNNN-*.md`.

## OGC SensorThings API spec

The implementation reference is OGC 15-078r6: <https://docs.ogc.org/is/15-078r6/15-078r6.html>.

## Reporting issues

Please open a GitHub issue with:

- What you expected vs. what happened.
- A minimal reproducer (request, response, server logs).
- The OGC spec section(s) you believe are relevant, if any.

Thank you for contributing.
