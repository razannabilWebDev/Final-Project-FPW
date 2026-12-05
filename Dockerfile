# syntax=docker/dockerfile:1

# ---------------------------------------------------------------------------
# Stage 1 — Build aset frontend (Vite + Tailwind)git fetch origin
# ---------------------------------------------------------------------------
FROM node:20-alpine AS node-build

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
RUN npm run build

# ---------------------------------------------------------------------------
# Stage 2 — Base runtime PHP 8.5 FPM + seluruh ekstensi Laravel 13.
# ---------------------------------------------------------------------------
FROM php:8.5-fpm-alpine AS php-base

RUN apk add --no-cache --virtual .build-deps $PHPIZE_DEPS \
    linux-headers icu-dev libzip-dev libpng-dev libjpeg-turbo-dev freetype-dev oniguruma-dev \
    && apk add --no-cache \
    icu-libs libzip libpng libjpeg-turbo freetype oniguruma \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-configure intl \
    && docker-php-ext-install -j"$(nproc)" \
    pdo_mysql mbstring bcmath intl zip exif gd pcntl \
    && printf "\n" | pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps

# ---------------------------------------------------------------------------
# Stage 3 — Install dependency Composer (tanpa dev)
# ---------------------------------------------------------------------------
FROM php-base AS php-deps

RUN apk add --no-cache git unzip
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install \
    --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

# ---------------------------------------------------------------------------
# Stage 4 — Image final production
# ---------------------------------------------------------------------------
FROM php-base

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html

COPY . .
COPY --from=php-deps /app/vendor ./vendor
COPY --from=node-build /app/public/build ./public/build

RUN composer dump-autoload --no-dev --optimize --no-interaction

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-settings.ini
COPY docker/zz-fpm.conf /usr/local/etc/php-fpm.d/zz-fpm.conf
COPY docker/entrypoint.sh /usr/local/bin/entrypoint

RUN chmod +x /usr/local/bin/entrypoint \
    && mkdir -p storage/app/public storage/framework/{cache,sessions,views} storage/logs bootstrap/cache \
    && chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache \
    && chmod -R 775 /var/www/html/storage /var/www/html/bootstrap/cache

EXPOSE 9000

ENTRYPOINT ["entrypoint"]
CMD ["php-fpm"]