ARG FRONTEND_SOURCE=local

FROM --platform=$BUILDPLATFORM node:22-bookworm AS frontend-local
WORKDIR /source
COPY package.json package-lock.json ./
RUN npm ci
COPY .gitignore tsconfig*.json vite.config.ts ./
COPY app/ ./app/
COPY resources/ ./resources/
RUN npm run build

FROM --platform=$BUILDPLATFORM node:22-bookworm AS frontend-registry
WORKDIR /source
ARG FRONTEND_PACKAGE
RUN --mount=type=secret,id=npmrc,target=/root/.npmrc,required=true \
    archive="$(npm pack --ignore-scripts --registry=https://npm.pkg.github.com "$FRONTEND_PACKAGE")" \
    && mkdir -p public/dist \
    && tar -xzf "$archive" --strip-components=2 -C public/dist package/dist \
    && test -f public/dist/.vite/manifest.json

FROM frontend-${FRONTEND_SOURCE} AS frontend

FROM nginx:1.31-alpine AS nginx
COPY docs/deploy-example/default.conf /etc/nginx/conf.d/default.conf
COPY public/ /var/www/html/public/
COPY --from=frontend /source/public/dist/ /var/www/html/public/dist/

FROM php:8.6-fpm AS php-base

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
COPY --from=frontend /source/public/dist/ ./public/dist/
COPY spark ./
COPY --from=dependencies /var/www/html/vendor/ ./vendor/

COPY docs/deploy-example/php.ini /usr/local/etc/php/conf.d/zz-phpback.ini
COPY docs/deploy-example/www.conf /usr/local/etc/php-fpm.d/zz-phpback.conf
COPY docs/deploy-example/start-php.sh /usr/local/bin/start-phpback

ENTRYPOINT ["sh", "/usr/local/bin/start-phpback"]
CMD ["php-fpm"]
