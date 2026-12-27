FROM dunglas/frankenphp:1-php8.5 AS base

RUN install-php-extensions intl opcache zip pdo_pgsql

RUN apt-get update \
    && apt-get install -y --no-install-recommends git \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_ALLOW_SUPERUSER=1

WORKDIR /app

# Image for a server: code and dependencies inside, no volume. Built by docker/compose.prod.yaml.
FROM base AS prod-builder

ENV APP_ENV=prod

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction

COPY . .

RUN composer dump-autoload --classmap-authoritative --no-dev --no-interaction \
    && composer dump-env prod \
    && composer run-script --no-dev post-install-cmd \
    && php bin/console asset-map:compile \
    && mkdir -p var/storage

FROM dunglas/frankenphp:1-php8.5 AS prod

ENV APP_ENV=prod

RUN install-php-extensions intl opcache zip pdo_pgsql \
    && useradd --system --create-home --home-dir /home/appuser appuser

RUN cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php/app.ini /usr/local/etc/php/conf.d/zz-app.ini
COPY docker/php/prod.ini /usr/local/etc/php/conf.d/zz-prod.ini

WORKDIR /app
COPY --from=prod-builder --chown=appuser:appuser /app /app
RUN mkdir -p /data /config /app/var/storage \
    && chown -R appuser:appuser /data /config /app/var

USER appuser

# Development image, the default target: the code is mounted by compose.yaml.
FROM base AS dev
