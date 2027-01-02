FROM php:8.6-cli-trixie@sha256:a0db6ef9e38b73a8f87ea30c1797bbb7425f4213488c98d43a25d989916b0a50

COPY --from=mlocati/php-extension-installer:2@sha256:584fcc217b94a10187367552f6571cd8680ee4bf22bd752f1087a7d55e35e7de /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/local/bin/composer

RUN install-php-extensions mbstring pdo_pgsql intl zip opcache

ADD https://github.com/krakjoe/pcov.git#3795c08561d69ca7f55f693492de59a65a6a182d /usr/src/php/ext/pcov
RUN docker-php-ext-install pcov \
    && echo 'memory_limit = 512M' > "$PHP_INI_DIR/conf.d/zz-dev.ini"

WORKDIR /app

CMD ["php", "-S", "0.0.0.0:8000", "-t", "public"]
