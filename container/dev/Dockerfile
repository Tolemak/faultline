FROM php:8.5-cli-trixie@sha256:50449b46baf90d8009a86cfd34d166d89c9a1b04cb44450f9e736dd9bde541bb

COPY --from=mlocati/php-extension-installer:2@sha256:584fcc217b94a10187367552f6571cd8680ee4bf22bd752f1087a7d55e35e7de /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/local/bin/composer

RUN install-php-extensions pdo_pgsql intl zip pcov opcache pcntl

WORKDIR /app

CMD ["php", "-S", "0.0.0.0:8000", "-t", "public"]
