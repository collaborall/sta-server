<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| ant-backend host routes for the SensorThings package
|--------------------------------------------------------------------------
|
| Intentionally empty. The collaborall/testbed-sensordata-server package
| owns route registration: its SensorThingsServiceProvider loads
| `routes/sta.php` exactly once under the `/v1.1` prefix and merges
| host-supplied middleware from `config('sensorthings.middleware')` into
| its own group. Re-evaluating the package route file here (e.g. with
| `require base_path('vendor/.../routes/sta.php')` inside a Route::group)
| would register every STA route a second time — at the host application
| root — which is the bug STA-016 fixes.
|
| If ant-backend ever needs to add host-specific routes that sit alongside
| `/v1.1/...` (e.g. an admin reload endpoint), declare them in this file.
| Anything that wraps the package routes belongs in the middleware list
| in Config/sensorthings.php, not here.
*/
