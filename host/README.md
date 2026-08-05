<!-- SPDX-License-Identifier: Apache-2.0 -->
# Host image — deploy from scratch

`collaborall/testbed-sensordata-server` is a Laravel **package**, not a
runnable app. This directory builds a thin Laravel 12 host image that mounts
the package and exposes it over HTTP. Use it as the reference for standing up
a fresh deployment.

## What's here

| Path | Purpose |
| --- | --- |
| `Dockerfile` | Multi-stage build: scaffolds Laravel 12, overlays `overlay/`, installs the package. |
| `overlay/` | Host-specific deltas: `SensorThingsServiceProvider` (DB connection + gates), `StaGate` middleware, `SensorThingsAccessPolicy`, config, routes, demo seeder. |
| `docker/entrypoint.sh` | First-boot: APP_KEY, waits for Postgres, runs migrations (idempotent). |
| `docker/nginx-site.conf` | nginx vhost for the php-fpm base image. |

## Deploy from scratch

1. **Provision Postgres** with the `timescaledb` and `postgis` extensions
   enabled (the package fails fast — `STA-503-EXT` — if either is missing).

2. **Configure `.env`** (see the package `.env.example` for the full key
   list). Minimum:

   ```dotenv
   APP_KEY=            # set explicitly to persist across container rebuilds
   STA_DB_HOST=db
   STA_DB_PORT=5432
   STA_DB_DATABASE=sensorthings
   STA_DB_USERNAME=sta
   STA_DB_PASSWORD=secret
   STA_DB_SSLMODE=prefer
   STA_BASE_URL=https://sta.example.org/v1.1
   STA_AUTH_MIDDLEWARE=auth:sanctum
   QUEUE_CONNECTION=database          # or `sync` (see step 5)
   # STA_MQTT_HOST=...                # only if RQ3 tasking publishes to MQTT
   ```

3. **Build & start the image.** The entrypoint generates `APP_KEY` (if unset)
   and runs migrations. Migrations are idempotent — Laravel records applied
   migrations and skips them on re-run, so re-using a data volume is safe and
   a genuine migration failure now aborts the boot (it is no longer swallowed).

   ```bash
   docker compose build && docker compose up -d
   ```

4. **Bootstrap the first user + token.** `sta:install` publishes config, runs
   migrations and creates an admin user. `--print-token` mints a token you can
   hand to the portal/connector or to the conformance runner:

   ```bash
   docker compose exec app php artisan sta:install \
     --email=admin@example.org --name=Admin --print-token
   ```

   Issue scoped tokens for clients via `POST /v1.1/auth/tokens`
   (abilities: `sta.read`, `sta.write`, `secrets.write`, …). The policy
   enforces token abilities, so a `sta.read`-only token cannot write.

5. **Run a queue worker.** Conformance runs (and any queued work) are
   dispatched to the `sta-conformance` queue in addition to `default`. Either
   set `QUEUE_CONNECTION=sync` (inline, no worker) or run a worker:

   ```bash
   docker compose exec app php artisan queue:work --queue=default,sta-conformance
   ```

6. **Verify.** `GET /v1.1/` returns the capabilities document; `GET /v1.1/health`
   is ungated. Run the conformance gate against the deployment (pass `--token`
   when it is gated):

   ```bash
   docker compose exec app php artisan sta:conformance \
     --server=https://sta.example.org/v1.1/ --token=<pat> --update-matrix
   ```

See [`../OGC-COMPLIANCE.md`](../OGC-COMPLIANCE.md) for the conformance matrix
and known deviations, and [`../QUALITY-GATES.md`](../QUALITY-GATES.md) for the
CI gates.
