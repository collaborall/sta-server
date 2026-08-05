# Installing the SensorThings module into ant-backend

These files stage the integration of `collaborall/testbed-sensordata-server` into the ant-backend Laravel application. They are not used by the package itself — they exist here as copy-paste artefacts for host applications that mount this package under `app/Modules/SensorThings/`.

The destination layout mirrors `ant-backend/app/Modules/SensorThings/`. When ant-backend is reachable, copy each file to its mirror path and follow the steps below.

## Files staged

| Source (this repo) | Destination in ant-backend |
| --- | --- |
| `app/Modules/SensorThings/SensorThingsServiceProvider.php` | `app/Modules/SensorThings/SensorThingsServiceProvider.php` |
| `app/Modules/SensorThings/Routes/sta.php` | `app/Modules/SensorThings/Routes/sta.php` (intentionally empty stub) |
| `app/Modules/SensorThings/Config/sensorthings.php` | `app/Modules/SensorThings/Config/sensorthings.php` |
| `app/Modules/SensorThings/Http/Middleware/StaGate.php` | `app/Modules/SensorThings/Http/Middleware/StaGate.php` |
| `app/Modules/SensorThings/Policies/SensorThingsAccessPolicy.php` | `app/Modules/SensorThings/Policies/SensorThingsAccessPolicy.php` |
| `app/Modules/SensorThings/docs/TECHNICAL.md` | `app/Modules/SensorThings/docs/TECHNICAL.md` |
| `config/database.snippet.md` | merge fenced snippets into `ant-backend/config/database.php` |
| `composer.snippet.md` | merge fenced snippets into `ant-backend/composer.json` |

## Steps

1. **Add the `pgsql_sta` connection.** Open `ant-backend/config/database.php` and merge the fenced PHP snippet from `config/database.snippet.md` into the `connections` array. The connection name is `pgsql_sta` — do not rename it.

2. **Require the package.** In `ant-backend/composer.json`, add the `require` entry from `composer.snippet.md`. During local development, also add the `path` repository entry it documents. After the package is published to a registry, the path repository is dropped.

3. **Run composer.** From `ant-backend/`:

   ```bash
   composer require collaborall/testbed-sensordata-server
   ```

4. **Copy the integration module.** Copy the eight files listed above into their mirror locations under `ant-backend/app/Modules/SensorThings/`.

5. **Register the host service provider.** Add `App\Modules\SensorThings\SensorThingsServiceProvider::class` to `config/app.php` providers (or the modules registry ant-backend uses, depending on its modular loader). The provider defines the Gate abilities and merges the host config override; it does **not** load routes — the package owns route registration under `/v1.1`. Host middleware (auth guard, `StaGate`, …) is declared in `config/sensorthings.php` under the `middleware` key and the package merges it into its own group, so the route file is evaluated exactly once (STA-016).

6. **Register the Gate abilities.** In `AuthServiceProvider` (or wherever ant-backend already registers gates), bind the abilities published by the integration `SensorThingsAccessPolicy`:

   ```php
   Gate::define('sta.read', [SensorThingsAccessPolicy::class, 'read']);
   Gate::define('sta.write', [SensorThingsAccessPolicy::class, 'write']);
   ```

7. **Set environment variables** in `ant-backend/.env`:

   ```ini
   STA_DB_HOST=...
   STA_DB_PORT=5432
   STA_DB_DATABASE=sensorthings
   STA_DB_USERNAME=...
   STA_DB_PASSWORD=...
   STA_BASE_URL=https://api.example.org/v1.1
   ```

8. **Run the migrations.** From `ant-backend/`:

   ```bash
   php artisan sta:install
   ```

9. **Verify** with `curl https://<host>/v1.1/` — the response should be the OGC capabilities document listing every entity set the service exposes (the eight OGC core sets plus any enabled extensions such as `TaskingCapabilities`).

10. **Start a queue worker (required for `POST /v1.1/conformance/runs`).** The HTTP wrapper around the OGC conformance test suite (STA-043, ADR-0018) executes asynchronously via Laravel's queue system. The job lands on a dedicated queue named `sta-conformance` so it does not starve the host's own background jobs. Run a worker that listens to both the default lane and the conformance lane:

    ```bash
    php artisan queue:work --queue=default,sta-conformance
    ```

    Hosts that never trigger a conformance run through HTTP can skip this step — the rest of the package (entity routes, `/v1.1/health`, `/v1.1/stats`) works without a worker. If the worker is missing when a `POST /v1.1/conformance/runs` arrives, the row sits at `status: queued` indefinitely and the portal's poll loop will surface this as "stuck".

    The package also registers a daily `sta:conformance:prune` task on the host's scheduler (30-day retention by default; override with `--days=`). For the prune to fire, the host must run the standard Laravel scheduler:

    ```bash
    php artisan schedule:work
    ```

    Production deployments typically wire `schedule:run` into cron instead. Hosts that already run the scheduler get the conformance prune for free.

## Permissions mapping

The default `SensorThingsAccessPolicy` denies everything. Edit it to map the ant-backend permission rows used by your tenant onto `sta.read` and `sta.write`. The TECHNICAL.md inside the staged module documents the convention.
