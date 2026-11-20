# Multi-stage image for the whole app. Targets:
#   build - PHP + Node; installs production dependencies and builds the Vite assets
#   app   - php-fpm runtime (also used for migrate, queue and scheduler)
#   web   - nginx serving public/ and passing PHP to app:9000
#   test  - PHP with dev dependencies, used only to run the test suite

FROM composer:2 AS composer
FROM node:22-bookworm-slim AS node

# ---------------------------------------------------------------------------
FROM php:8.3-cli-bookworm AS php-tools

# Composer extracts dists with unzip; Node is needed because the Vue starter kit's
# Vite plugins (Wayfinder) run `php artisan` during the asset build, so one stage
# must have both PHP and Node.
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

WORKDIR /var/www/html

# Composer's per-file download timeout is max(default_socket_timeout, 300 s), which
# large dists (phpstan is ~30 MB) can exceed on slow links.
ENV COMPOSER_CACHE_DIR=/tmp/composer-cache
RUN echo "default_socket_timeout = 1800" > /usr/local/etc/php/conf.d/composer.ini

# ---------------------------------------------------------------------------
FROM php-tools AS build

# Dependencies first so code changes don't re-download them.
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    composer install --no-dev --prefer-dist --no-scripts --no-autoloader --no-interaction

COPY package.json package-lock.json .npmrc ./
RUN --mount=type=cache,target=/root/.npm \
    npm ci --no-audit --no-fund

COPY . .
# Vite bakes VITE_* variables into the bundle at build time, and the image has no .env.
ARG VITE_APP_NAME=Pixelforge
ENV VITE_APP_NAME=${VITE_APP_NAME}
# .dockerignore leaves runtime directories empty; make sure they exist.
RUN mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions \
        storage/framework/views bootstrap/cache \
    && composer dump-autoload --optimize --no-dev \
    && npm run build \
    && rm -rf node_modules

# ---------------------------------------------------------------------------
FROM php:8.3-fpm-alpine AS app

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql bcmath intl opcache pcntl zip

COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/fpm.conf /usr/local/etc/php-fpm.d/zz-app.conf

WORKDIR /var/www/html
COPY --from=build --chown=www-data:www-data /var/www/html /var/www/html

USER www-data
EXPOSE 9000
CMD ["php-fpm"]

# ---------------------------------------------------------------------------
FROM nginx:1.27-alpine AS web

COPY docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=build /var/www/html/public /var/www/html/public

# ---------------------------------------------------------------------------
FROM php-tools AS test

COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    composer install --prefer-dist --no-scripts --no-autoloader --no-interaction

COPY . .
RUN mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions \
        storage/framework/views bootstrap/cache
# Tests use in-memory SQLite and Http::fake() (see phpunit.xml); they only need an APP_KEY.
RUN composer dump-autoload --optimize \
    && cp .env.example .env \
    && php artisan key:generate --force

CMD ["php", "artisan", "test"]
