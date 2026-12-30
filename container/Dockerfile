FROM php:8.5-apache-trixie@sha256:482f5e761acf3dae9115046094165205ec33f6492de9d0f1fc714a634f2b2d5e AS base

COPY --from=mlocati/php-extension-installer:2@sha256:584fcc217b94a10187367552f6571cd8680ee4bf22bd752f1087a7d55e35e7de /usr/bin/install-php-extensions /usr/local/bin/

RUN install-php-extensions pdo_pgsql intl opcache pcntl \
    && a2enmod headers expires \
    && a2dismod -f autoindex negotiation status \
    && rm -rf /var/www/html

COPY container/php/production.ini "$PHP_INI_DIR/conf.d/zz-faultline.ini"
COPY container/apache/faultline.conf /etc/apache2/sites-available/000-default.conf
COPY container/apache/limits.conf /etc/apache2/conf-enabled/zz-limits.conf

ENV FAULTLINE_PHP_MEMORY=96M

WORKDIR /app

FROM base AS build

COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/local/bin/composer
RUN install-php-extensions zip

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    COMPOSER_ALLOW_SUPERUSER=1

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress

COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative \
    && php bin/console importmap:install \
    && php bin/console asset-map:compile \
    && php bin/console cache:warmup

FROM base AS runtime

ENV APP_ENV=prod \
    APP_DEBUG=0

COPY --from=build /app /app
RUN chown -R www-data:www-data /app/var
