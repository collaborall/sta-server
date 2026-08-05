# sta-server

> An OGC SensorThings API v1.1 server as a Laravel 12 composer package — clean-room implementation against the spec, with the Geonovum RQ3 OpenCitySense device-management extension on top.

[![License: Apache 2.0](https://img.shields.io/badge/license-Apache--2.0-blue.svg)](LICENSE)
[![CI](https://img.shields.io/badge/ci-pending-lightgrey.svg)](#)
[![OGC STA v1.1](https://img.shields.io/badge/OGC%20STA-v1.1-success.svg)](https://docs.ogc.org/is/15-078r6/15-078r6.html)

## Context

`sta-server` is a host-agnostic Laravel 12 package that implements the
[OGC SensorThings API v1.1 (15-078r6)](https://docs.ogc.org/is/15-078r6/15-078r6.html)
and adds the device-management entities proposed by the **Geonovum
Testbed Sensordata 2025, Research Question 3** (RQ3 / OpenCitySense by
Fraunhofer IOSB).

It was built for the Geonovum testbed. It is **not** a port of, nor
derived from, the [FROST-Server](https://github.com/FraunhoferIOSB/FROST-Server)
Java reference implementation: this is a clean-room codebase written
against the OGC specification, with FROST used only as a behavioural
oracle when the spec is ambiguous. The RQ3 data-model is inspired by
Fraunhofer's OpenCitySense extension, re-implemented in idiomatic
Laravel / Eloquent.

## Features

- **STA v1.1 core entities** — Things, Locations, HistoricalLocations,
  Sensors, ObservedProperties, Datastreams, Observations (TimescaleDB
  hypertable), FeaturesOfInterest.
- **OData query options** — `$filter`, `$expand`, `$select`, `$orderby`,
  `$top`, `$skip`, `$count` on every collection (with documented gaps,
  see [`docs/conformance/`](docs/conformance/)).
- **OGC Tasking extension (minimal subset of 17-079r1)** —
  `TaskingCapability` + `Task`, no `Actuator` for now.
- **RQ3 / OpenCitySense data-model extension** — `DeviceModels`,
  `Configurations`, `DeviceSecrets`, `controlling_connector` link on
  Things. End-to-end onboarding flow as described in the testbed.
- **MQTT publish on Tasks** — when a Task transitions to `pending`, the
  server publishes to `v1.1/Tasks/{taskingCapabilityId}` so connectors
  can react without polling.
- **Encrypted device secrets** — per-device credentials sealed with the
  connector's libsodium public key. The server stores ciphertext only;
  decryption happens client-side at the connector.
- **Sanctum-based auth** — pluggable, no hard guard dependency. Comes
  with login / token CRUD endpoints out of the box.
- **CORS** — allowed-origins, credentials, and preflight handling
  configurable via env.
- **Management endpoints** — `/v1.1/health`, `/v1.1/stats`, and an HTTP
  wrapper around the `sta:conformance` CLI for in-portal compliance runs.

## Quick start

```bash
composer require collaborall/testbed-sensordata-server
php artisan vendor:publish --tag=sensorthings-config
php artisan migrate
php artisan sta:install
```

The host Laravel 12 application must define a `pgsql_sta` connection
pointing at Postgres 16+ with the `timescaledb` and `postgis` extensions
installed. The package never accesses the host's primary DB.

For a self-contained dev environment:

```bash
git clone <repo-url> sta-server
cd sta-server
composer install
docker compose up -d        # boots Postgres 16 + TimescaleDB + PostGIS
vendor/bin/pest
```

## Configuration

After publishing, every key lives in `config/sensorthings.php`. The
important env vars:

| Env var | Default | Purpose |
| --- | --- | --- |
| `STA_DB_HOST` | — | Postgres host for the dedicated STA database. |
| `STA_DB_PORT` | `5432` | Postgres port. |
| `STA_DB_DATABASE` | `sensorthings` | Database name. |
| `STA_DB_USERNAME` / `STA_DB_PASSWORD` | — | Postgres credentials. |
| `STA_DB_SCHEMA` | `public` | Schema search path. |
| `STA_BASE_URL` | (inbound URL) | Absolute prefix used to build `@iot.selfLink`. |
| `STA_AUTH_SANCTUM` | `true` | Apply `auth:sanctum` to STA routes. |
| `STA_AUTH_COOKIE_NAME` | `access_token` | Cookie name when reading bearer from cookies. |
| `STA_AUTH_COOKIE_BEARER` | `true` | Accept bearer-token from cookie in addition to `Authorization`. |
| `STA_CORS_ALLOWED_ORIGINS` | `''` | Comma-separated list of allowed origins (`*` permitted in dev). |
| `STA_CORS_ALLOW_CREDENTIALS` | `true` | Include `Access-Control-Allow-Credentials`. |
| `STA_MQTT_HOST` | — | Broker host for Task publish (optional — server falls back to log-warn). |
| `STA_MQTT_PORT` | `1883` | Broker port. |
| `STA_MQTT_TLS` | `false` | Use TLS to the broker. |
| `STA_MQTT_USER` / `STA_MQTT_PASS` | — | Broker credentials. |
| `STA_MQTT_TOPIC_PREFIX` | `v1.1` | Topic prefix; defaults to the OGC version namespace. |

## API surface

| Endpoint group | Sections | Notes |
| --- | --- | --- |
| `GET /v1.1/` | OGC §9.2 | Capabilities document. |
| `/v1.1/Things`, `/Locations`, `/Sensors`, … | OGC §10 | Full CRUD + OData. |
| `/v1.1/Datastreams`, `/Observations` | OGC §10 | Observations on a TimescaleDB hypertable. |
| `/v1.1/DeviceModels`, `/Configurations`, `/DeviceSecrets` | RQ3 §1.2–1.6 | OpenCitySense extension. |
| `/v1.1/TaskingCapabilities`, `/Tasks` | OGC 17-079r1 (subset) | `POST /Tasks` triggers MQTT publish. |
| `/v1.1/Things({id})/ControlledDevices`, `/ControllingConnector` | RQ3 §1.8 | Self-referencing Thing relation. |
| `/v1.1/auth/login`, `/auth/me`, `/auth/tokens` | Sanctum | Personal-access-token management. |
| `/v1.1/health`, `/v1.1/stats` | Management | Outside the OGC spec — see `docs/management-api-spec.md`. |
| `/v1.1/conformance/runs` | Management | Async conformance-run trigger + report. |

## Auth flow

The package ships a three-step bootstrap so a brand-new install can be
used end-to-end without touching the database directly.

```bash
# 1. Provision the first admin user (interactive — also accepts --name / --email / --password).
php artisan sta:install

# 2. Exchange credentials for a session cookie + bearer token.
curl -X POST https://sta.example.org/v1.1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"admin@example.org","password":"…"}'

# 3. Create a long-lived API token for a connector or service account.
curl -X POST https://sta.example.org/v1.1/auth/tokens \
  -H 'Authorization: Bearer <session-token>' \
  -H 'Content-Type: application/json' \
  -d '{"name":"connector-rotterdam","abilities":["sta.read","sta.write"]}'
```

Both `sta.read` and `sta.write` Gate abilities must be registered by the
host application; the package never references a guard directly.

## Testing

```bash
composer install
docker compose up -d
composer test                  # vendor/bin/pest --coverage --min=85
vendor/bin/phpstan analyse     # level max
vendor/bin/pint --test         # formatting
vendor/bin/rector --dry-run    # refactor lint
```

Pest runs against a real Postgres + TimescaleDB + PostGIS instance — no
SQLite mocks. CI mirrors these gates plus an OpenAPI sync check and
`composer audit`.

## Architecture

The architecture decisions are recorded as ADRs under [`docs/adr/`](docs/adr/).
Conformance status and the known OGC deviations live in
[`OGC-COMPLIANCE.md`](OGC-COMPLIANCE.md); the engineering invariants are in
[`RULES.md`](RULES.md) and the CI gates in
[`QUALITY-GATES.md`](QUALITY-GATES.md).

## References

- OGC SensorThings API Part 1: Sensing v1.1 — [15-078r6](https://docs.ogc.org/is/15-078r6/15-078r6.html)
- OGC SensorThings API Part 2: Tasking Core v1.0 — [17-079r1](https://docs.ogc.org/is/17-079r1/17-079r1.html)
- Geonovum Testbed Sensordata 2025 — RQ3 Device Registration:
  <https://geonovum.github.io/Testbed-sensordata/#research-question-3-device-registration>
- Fraunhofer IOSB FROST-Server (reference OGC STA implementation, used
  as behavioural oracle only): <https://github.com/FraunhoferIOSB/FROST-Server>

## License

Apache License 2.0 — see [`LICENSE`](LICENSE).
Documentation under `docs/` is published CC-BY 4.0 per the Geonovum tender.

## Contributing

See [`CONTRIBUTING.md`](CONTRIBUTING.md). Issues and pull requests
welcome; please open an issue for any non-trivial change so we can agree
on scope first.
