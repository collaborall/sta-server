# SensorThings module — technical wiring

This document describes how `app/Modules/SensorThings/` wires the `collaborall/testbed-sensordata-server` composer package into ant-backend.

## Files

| File | Purpose |
| --- | --- |
| `SensorThingsServiceProvider.php` | Boots the host module: merges the host config override and defines the `sta.read` / `sta.write` Gate abilities. Does **not** load routes — the package owns route registration. |
| `Routes/sta.php` | Intentionally empty stub. The package registers its own route file under `/v1.1`; declare host-specific routes here only if needed alongside the STA tree. |
| `Config/sensorthings.php` | Host-side overrides — auth guard, gates, absolute base URL, and the `middleware` list the package merges into its own route group. |
| `Http/Middleware/StaGate.php` | Splits incoming requests into read (`GET`/`HEAD`/`OPTIONS`) and write (everything else) and calls the right Gate. Denials throw `ForbiddenException` so the package's `StaExceptionRenderer` emits the OGC error envelope (STA-403). |
| `Policies/SensorThingsAccessPolicy.php` | Maps ant-backend permission rows onto `sta.read` and `sta.write` abilities. |

## Authentication flow

1. Request arrives at `/v1.1/...`.
2. The package's route group runs the host-supplied middleware list from `config('sensorthings.middleware')` — first ant-backend's configured auth guard (`auth:sanctum` by default), then `StaGate`.
3. The auth middleware resolves the user or returns 401.
4. `StaGate` reads the request method and calls `Gate::denies('sta.read'|'sta.write')`; a denial throws `Collaborall\TestbedSensordataServer\Exceptions\ForbiddenException` which renders as the STA-403 OGC envelope (RULES.md R4.4).
5. `SensorThingsAccessPolicy` evaluates the ability against the user's ant-backend permission rows.
6. Request is handed to the package controller.

## Why the host doesn't wrap the package routes

Earlier drafts of this integration shipped a host-side `Routes/sta.php` that wrapped `vendor/.../routes/sta.php` in a second `Route::group([...])` to attach the host middleware. That meant every STA route was evaluated twice — once by the package provider (with the `/v1.1` prefix) and once by the host wrapper (without the prefix) — leaking duplicate routes at the host application root. STA-016 fixes this by having the host contribute middleware declaratively through `config('sensorthings.middleware')`; the package merges that list into its own group, so the route file is loaded exactly once.

## Where to add new permission mappings

In `SensorThingsAccessPolicy`. The default checks a `hasPermission()` method on the user object — replace this with whatever convention ant-backend already uses (e.g. Spatie permission strings, RBAC table lookups). Keep both abilities (`read`, `write`) distinct; conflating them violates RULES.md R6.1.

## What NOT to add here

- Controllers, models, OData parsing, observation storage — these live in the package.
- Database migrations for SensorThings tables — published by the package, applied via `php artisan sta:install` which runs `migrate --database=pgsql_sta`.
- Endpoint logic of any kind. If a feature spans both the package and ant-backend, the package gets the contract (interface/config key) and ant-backend provides the implementation here.

## Verifying the wiring

```bash
# Inside ant-backend
curl -H "Authorization: Bearer <token>" https://<host>/v1.1/
```

Expected response: HTTP 200 with the OGC capabilities document. A 401 indicates the auth middleware did not let the request through; a 403 indicates the `sta.read` ability denies the user — the policy mapping needs updating.
