FROM php:fpm

RUN apt-get update \
    && apt-get install -y --no-install-recommends libcurl4-openssl-dev libicu-dev libonig-dev libzip-dev \
    && docker-php-ext-install curl intl mbstring mysqli zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html

COPY app/ ./app/
COPY public/ ./public/
COPY writable/ ./writable/
COPY spark composer.json composer.lock ./

COPY docs/deploy-example/php.ini /usr/local/etc/php/conf.d/zz-phpback.ini
COPY docs/deploy-example/www.conf /usr/local/etc/php-fpm.d/www.conf

RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader \
    && chown -R www-data:www-data writable

EXPOSE 9000

CMD ["php-fpm"]
