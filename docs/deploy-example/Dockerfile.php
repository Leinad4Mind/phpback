FROM php:8.4-fpm AS php-base

RUN apt-get update \
    && apt-get install -y --no-install-recommends libicu-dev libonig-dev \
    && docker-php-ext-install -j"$(nproc)" intl mbstring mysqli \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

FROM php-base AS dependencies
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY composer.json composer.lock ./
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist \
    && composer check-platform-reqs --no-dev

FROM php-base AS runtime
COPY app/ ./app/
COPY public/ ./public/
COPY spark ./
COPY --from=dependencies /var/www/html/vendor/ ./vendor/

COPY docs/deploy-example/php.ini /usr/local/etc/php/conf.d/zz-phpback.ini
COPY docs/deploy-example/www.conf /usr/local/etc/php-fpm.d/zz-phpback.conf
COPY docs/deploy-example/start-php.sh /usr/local/bin/start-phpback

ENTRYPOINT ["sh", "/usr/local/bin/start-phpback"]
CMD ["php-fpm"]
