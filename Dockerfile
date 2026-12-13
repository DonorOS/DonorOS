# syntax=docker/dockerfile:1

# DonorOS production image.
#
# The base image runs as the unprivileged www-data user, serves HTTP on 8080
# through FrankenPHP, and ships a HEALTHCHECK that requests HEALTHCHECK_PATH.
# All runtime configuration is supplied through environment variables.

ARG PHP_VERSION=8.4
ARG NODE_VERSION=24

############################################
# Base: PHP runtime with required extensions
############################################
FROM serversideup/php:${PHP_VERSION}-frankenphp AS base

USER root
RUN install-php-extensions intl
USER www-data

############################################
# Application code and production Composer dependencies
############################################
FROM base AS app

# The official extensions are path packages, so Composer needs them in place
# before it installs.
COPY --chown=www-data:www-data composer.json composer.lock ./
COPY --chown=www-data:www-data extensions ./extensions
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader

COPY --chown=www-data:www-data . .
RUN mkdir -p bootstrap/cache storage/app/public storage/fonts storage/framework/cache/data \
        storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --no-dev --optimize

############################################
# Front-end assets
############################################
FROM node:${NODE_VERSION}-slim AS assets

WORKDIR /app

COPY package.json package-lock.json .npmrc ./
RUN npm ci --no-audit --no-fund

# The theme imports Filament's stylesheets from vendor/ and scans app/,
# resources/, and extensions/ for class names.
COPY --from=app /var/www/html/vendor ./vendor
COPY vite.config.js ./
COPY app ./app
COPY resources ./resources
COPY extensions ./extensions
RUN npm run build

############################################
# Production image
############################################
FROM base

# On start: link storage, run pending migrations, and cache configuration,
# routes, views, and events. Set AUTORUN_ENABLED=false on containers that
# should not do this, such as queue workers.
ENV AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION_ISOLATION=true \
    HEALTHCHECK_PATH=/up \
    PHP_OPCACHE_ENABLE=1

COPY --chown=www-data:www-data --from=app /var/www/html /var/www/html
COPY --chown=www-data:www-data --from=assets /app/public/build /var/www/html/public/build

USER www-data
