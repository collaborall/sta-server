# `pgsql_sta` connection — snippet for `ant-backend/config/database.php`

Add the key below inside the existing `connections` array. Do **not** replace the existing default connection — ant-backend's MySQL connection stays untouched.

All STA migrations and queries target this connection. The package's `ExtensionGuard` refuses to boot if `timescaledb` and `postgis` are absent.

```php
<?php

declare(strict_types=1);

return [
    'pgsql_sta' => [
        'driver' => 'pgsql',
        'host' => env('STA_DB_HOST', '127.0.0.1'),
        'port' => env('STA_DB_PORT', '5432'),
        'database' => env('STA_DB_DATABASE', 'sensorthings'),
        'username' => env('STA_DB_USERNAME', 'sta'),
        'password' => env('STA_DB_PASSWORD', ''),
        'charset' => 'utf8',
        'prefix' => '',
        'prefix_indexes' => true,
        'search_path' => env('STA_DB_SCHEMA', 'public'),
        'sslmode' => env('STA_DB_SSLMODE', 'prefer'),
    ],
];
```
