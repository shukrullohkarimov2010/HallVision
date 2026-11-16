# syntax=docker/dockerfile:1.7
# HallVision backend (Laravel, PHP 8.3). One image, four roles selected by the command (docs/01 section 4):
#   php-fpm (default) | queue:work | schedule:work | reverb:start.   Build context: ./backend

# ---- composer dependencies (no dev packages) ---------------------------------------------------------------------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# Extensions are installed in the runtime stage; the composer image does not have them, hence the platform flag.
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --prefer-dist --optimize-autoloader --ignore-platform-reqs

# ---- runtime -----------------------------------------------------------------------------------------------------
FROM php:8.3-fpm-bookworm AS runtime
COPY --from=ghcr.io/mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
# pdo_mysql: MySQL 8; gd+zip+intl: Excel/PDF exports; bcmath+gmp: 2FA; pcntl+sockets: queue worker signals and Reverb
RUN install-php-extensions pdo_mysql bcmath gd gmp intl opcache pcntl sockets zip \
    && rm -rf /var/lib/apt/lists/*
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-hallvision.ini

WORKDIR /var/www/backend
COPY --from=vendor /app/vendor ./vendor
COPY . .
RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && chown -R www-data:www-data storage bootstrap/cache \
    && php artisan package:discover --ansi

COPY docker/entrypoint.sh /usr/local/bin/hv-entrypoint
RUN chmod +x /usr/local/bin/hv-entrypoint

USER www-data
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr
ENTRYPOINT ["hv-entrypoint"]
CMD ["php-fpm"]
EXPOSE 9000 8081
