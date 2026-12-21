# syntax=docker/dockerfile:1
#
# onse-ops — one multi-mode image (FrankenPHP = Caddy + PHP).
# The role is chosen at runtime by CONTAINER_MODE:
#   app        web server on :80 (runs migrations + idempotent seeders first)
#   queue      queue worker
#   scheduler  cron runner (schedule:work)
#   all        all three in one container (small installs, hosted instances)
# Build once, one container per mode (or one container in `all` mode).

# PHP pinned to an exact patch release so upgrades are a reviewed diff.
ARG FRANKENPHP_IMAGE=dunglas/frankenphp:1.14.2-php8.5.14-bookworm

# ---- Base: PHP runtime + extensions ----
FROM ${FRANKENPHP_IMAGE} AS base
WORKDIR /app
# Redis uses the pure-PHP predis client, so no phpredis extension.
RUN install-php-extensions pdo_pgsql pgsql pcntl bcmath intl zip
# qpdf stamps signatures into uploaded PDFs (signature boxes).
RUN apt-get update && apt-get install -y --no-install-recommends qpdf \
    && rm -rf /var/lib/apt/lists/*
COPY docker/php.ini "$PHP_INI_DIR/conf.d/zz-app.ini"

# ---- Vendor: production PHP dependencies ----
FROM base AS vendor
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
RUN composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts --no-autoloader
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && php artisan package:discover --ansi

# ---- Frontend: assets (the Wayfinder plugin calls `php artisan`, so build on PHP) ----
FROM vendor AS frontend
COPY --from=node:24-bookworm-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:24-bookworm-slim /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx
# Sentry for the browser is configured at build time.
ARG VITE_SENTRY_DSN=""
ARG VITE_SENTRY_ENVIRONMENT=""
ARG VITE_SENTRY_RELEASE=""
ENV VITE_SENTRY_DSN=${VITE_SENTRY_DSN} \
    VITE_SENTRY_ENVIRONMENT=${VITE_SENTRY_ENVIRONMENT} \
    VITE_SENTRY_RELEASE=${VITE_SENTRY_RELEASE} \
    VITE_APP_NAME=onse-ops
RUN npm ci --ignore-scripts && npm run build

# ---- Production runtime ----
FROM base AS production
COPY --from=vendor /app /app
COPY --from=frontend /app/public/build /app/public/build
RUN rm -rf node_modules tests .github \
    && chown -R www-data:www-data storage bootstrap/cache

COPY docker/Caddyfile /etc/caddy/Caddyfile
COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint

# The release workflow passes the tag (v1.2.0); local builds say "dev".
ARG APP_VERSION=dev
LABEL org.opencontainers.image.source="https://github.com/Onse-Ops/onse" \
      org.opencontainers.image.licenses="AGPL-3.0-or-later" \
      org.opencontainers.image.version="${APP_VERSION}"

ENV APP_VERSION=${APP_VERSION} \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    SERVER_NAME=:80 \
    CONTAINER_MODE=app

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD [ "$CONTAINER_MODE" != "app" ] && [ "$CONTAINER_MODE" != "all" ] || php -r 'exit(@file_get_contents("http://127.0.0.1/up") === false ? 1 : 0);'
ENTRYPOINT ["/usr/local/bin/entrypoint"]

# ---- Dev: production + composer and tools ----
FROM production AS dev
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN apt-get update && apt-get install -y --no-install-recommends unzip git \
    && rm -rf /var/lib/apt/lists/*
