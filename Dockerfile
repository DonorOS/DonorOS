# syntax=docker/dockerfile:1

# DonorOS production image.
#
# One image runs the application, the queue worker, and the scheduler. The
# Compose stack starts it with a different command for each. It serves HTTP
# on 8080 through FrankenPHP as the unprivileged www-data user, holds no
# development dependencies, and takes all of its configuration from the
# environment. Nothing secret is built into it.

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
RUN mkdir -p bootstrap/cache storage/app/private storage/app/public storage/fonts \
        storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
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

# The code in an image never changes, so OPcache keeps every script
# compiled and does not look at the files again.
ENV PHP_OPCACHE_ENABLE=1 \
    PHP_OPCACHE_VALIDATE_TIMESTAMPS=0 \
    PHP_OPCACHE_MEMORY_CONSUMPTION=256 \
    PHP_OPCACHE_INTERNED_STRINGS_BUFFER=32 \
    PHP_OPCACHE_MAX_ACCELERATED_FILES=32531

# The largest upload is a 10 MB import file. A request much larger than
# that is refused before it is read.
ENV PHP_UPLOAD_MAX_FILE_SIZE=12M \
    PHP_POST_MAX_SIZE=16M

# On start, cache configuration, routes, views, and events for the
# environment the container was given, and apply pending migrations one
# container at a time. The Compose stack migrates in a service of its own
# and sets AUTORUN_LARAVEL_MIGRATION=false on the rest.
ENV AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION_ISOLATION=true \
    AUTORUN_LARAVEL_STORAGE_LINK=false \
    HEALTHCHECK_PATH=/up \
    SHOW_WELCOME_MESSAGE=false

# A container's log is what it writes to standard error, where Docker and
# any platform that runs the image collect it.
ENV LOG_CHANNEL=stderr

# Forwarded headers are believed only where TRUSTED_PROXIES says so, through
# config/trustedproxy.php. The web server trusts no proxy of its own.
ENV TRUSTED_PROXY=off

# The application belongs to root and is read by www-data, which can write
# only where the application keeps its caches and temporary files.
COPY --chown=root:root --from=app /var/www/html /var/www/html
COPY --chown=root:root --from=assets /app/public/build /var/www/html/public/build

USER root
RUN chown root:root /var/www/html \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache
USER www-data
