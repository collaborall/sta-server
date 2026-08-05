#!/usr/bin/env bash
# First-boot setup: APP_KEY, migrations, sta:install. Idempotent.
set -euo pipefail

cd /var/www/html

# Materialise .env from .env.example on first boot only. Env-vars from the
# container override anything in this file at runtime via Laravel's env()
# fallback, so this file is mostly a structural placeholder.
if [[ ! -f .env ]]; then
    cp .env.example .env
fi

# Generate APP_KEY when missing. We accept per-container churn — the demo
# stack should set APP_KEY explicitly in compose to persist across rebuilds.
if [[ -z "${APP_KEY:-}" ]] && ! grep -qE '^APP_KEY=base64:' .env; then
    php artisan key:generate --force
fi

# Wait for Postgres to be ready before migrating. The compose healthcheck
# already gates `depends_on`, but a busy host can still take a beat.
attempt=0
until php -r "
    new PDO(
        'pgsql:host=' . getenv('STA_DB_HOST') . ';port=' . getenv('STA_DB_PORT') . ';dbname=' . getenv('STA_DB_DATABASE'),
        getenv('STA_DB_USERNAME'),
        getenv('STA_DB_PASSWORD')
    );
" 2>/dev/null; do
    attempt=$((attempt + 1))
    if (( attempt >= 30 )); then
        echo "pgsql_sta not reachable after 30 attempts — bailing" >&2
        exit 1
    fi
    echo "waiting for pgsql_sta ($attempt/30)..."
    sleep 2
done

# Apply migrations. Laravel's migrator is idempotent by design — it records
# applied migrations in the `migrations` table and skips them on re-run — so
# re-using a volume is safe WITHOUT swallowing errors. A genuine migration
# failure (bad SQL, missing extension) must abort the boot instead of being
# hidden by `|| true`, which previously masked real breakage as success.
#
# `--realpath` lets us point at both the host scaffold migrations and the
# package migrations (vendored, outside the app's migrations dir) in one run.
php artisan migrate --force --no-interaction \
    --path=database/migrations \
    --path=vendor/collaborall/testbed-sensordata-server/database/migrations

# Hand off to the base image's supervisord (nginx + php-fpm).
exec "$@"
