ARG PHP_VERSION=8.4
FROM php:${PHP_VERSION}-cli AS php-base

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libonig-dev unzip \
    && docker-php-ext-install -j"$(nproc)" intl mbstring mysqli \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY docker/lab/with-writable.sh /usr/local/bin/with-writable
ENTRYPOINT ["sh", "/usr/local/bin/with-writable"]

FROM php-base AS composer-base
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
ENV COMPOSER_ALLOW_SUPERUSER=1

FROM composer-base AS production-deps
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
    && composer check-platform-reqs --no-dev

FROM composer-base AS tests
RUN composer install --no-interaction --no-progress --prefer-dist \
    && composer check-platform-reqs
CMD ["vendor/bin/phpunit", "--colors=never"]

FROM php-base AS web
COPY --from=production-deps /app/vendor ./vendor
CMD ["php", "-S", "0.0.0.0:8080", "-t", "public"]
