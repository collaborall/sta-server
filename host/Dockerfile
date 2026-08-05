# Multi-stage: scaffold Laravel via composer create-project, then overlay our
# host-specific deltas. Keeps the repo clean of the Laravel skeleton.

ARG PHP_VERSION=8.4

# ---------- Stage 1: scaffold + composer install ----------
FROM serversideup/php:${PHP_VERSION}-cli-bookworm AS build

USER root
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /scaffold

# Scaffold a fresh Laravel 12 skeleton.
RUN composer create-project --prefer-dist --no-interaction \
        "laravel/laravel:^12.0" .

# Bring the package source in. The sta-server package lives as a sibling
# worktree; we copy it into the build context so composer can resolve the
# path repo without a network round-trip.
COPY --from=sta-server / /sta-server

# Apply the host overlay: composer.json (with path repo + package),
# bootstrap/providers.php, app/Modules/SensorThings/*, app/Providers/*,
# routes/api.php.
COPY overlay/ /scaffold/

# Install runtime deps + the STA package + Sanctum. --no-dev to keep the
# image lean.
RUN composer update --no-interaction --no-dev --prefer-dist --no-progress \
    && composer require --no-interaction --no-update \
        collaborall/testbed-sensordata-server:@dev \
        laravel/sanctum:^4.0 \
    && composer update --no-interaction --no-dev --prefer-dist --no-progress

# The sta-server package brings its own `users` AND `personal_access_tokens`
# migrations (both on the dedicated pgsql_sta connection). Laravel's default
# scaffold ships an `0001_01_01_*_create_users_table.php`, and we don't want
# to publish Sanctum's stock migration either — both would collide with the
# package's at runtime. Strip them out before any migrate runs.
RUN rm -f database/migrations/0001_01_01_000000_create_users_table.php

# Publish sensorthings config only (Sanctum migration intentionally skipped —
# see comment above).
RUN php artisan vendor:publish --tag=sensorthings-config || true

# Drop dev artefacts the runtime image doesn't need.
RUN rm -rf tests/ .git/ .github/ /sta-server

# ---------- Stage 2: runtime ----------
FROM serversideup/php:${PHP_VERSION}-fpm-nginx-bookworm AS runtime

ENV SSL_MODE=off
ENV PHP_OPCACHE_ENABLE=1
ENV PHP_DATE_TIMEZONE=Europe/Amsterdam
ENV LOG_OUTPUT_LEVEL=info

USER root
RUN apt-get update \
    && apt-get install -y --no-install-recommends \
        # Postgres client + extensions for the pdo_pgsql connection.
        libpq5 \
    && rm -rf /var/lib/apt/lists/*

COPY --from=build --chown=www-data:www-data /scaffold /var/www/html

# Custom nginx vhost (defaults to /var/www/html/public, but we tighten
# headers + add health bypass).
COPY --chown=www-data:www-data docker/nginx-site.conf /etc/nginx/sites-available/default

# Entrypoint runs migrations + key gen on first boot. Stays root so the
# downstream `docker-php-serversideup-s6-init` (which insists on root) can
# bootstrap supervisord; serversideup's own scripts drop privileges to
# www-data for php-fpm/nginx workers internally.
COPY docker/entrypoint.sh /usr/local/bin/sta-entrypoint
RUN chmod +x /usr/local/bin/sta-entrypoint

# `docker-php-serversideup-s6-init` insists on PID-1 root; the base image
# may switch USER back to www-data at the end of its layer chain.
USER root

# Chain into the base image's s6 init via its own entrypoint wrapper. The
# base image expects `/init` as CMD (s6-overlay PID 1) and runs it through
# `docker-php-serversideup-entrypoint` which sets env conversions and FPM
# socket perms. Our entrypoint does its work then `exec`s the same chain.
ENTRYPOINT ["/usr/local/bin/sta-entrypoint"]
CMD ["docker-php-serversideup-entrypoint", "/init"]
