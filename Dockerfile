FROM php:8.4-fpm-alpine AS base

RUN apk add --no-cache \
    nginx \
    supervisor \
    sqlite-libs \
    sqlite-dev \
    postgresql-dev \
    icu-dev \
    libpng-dev \
    oniguruma-dev \
    libzip-dev \
    linux-headers \
    curl \
    git \
    bash

RUN docker-php-ext-install \
    pdo_sqlite \
    intl \
    pdo_mysql \
    pdo_pgsql \
    mbstring \
    zip \
    gd \
    bcmath \
    opcache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

COPY .docker/php/php.ini /usr/local/etc/php/conf.d/flowform.ini
COPY .docker/php/opcache.ini /usr/local/etc/php/conf.d/opcache.ini
COPY .docker/nginx/default.conf /etc/nginx/http.d/default.conf
COPY .docker/supervisor/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY --chmod=755 .docker/entrypoint.sh /usr/local/bin/flowform-entrypoint

WORKDIR /var/www/html

COPY --chown=www-data:www-data . .

RUN composer install --no-dev --optimize-autoloader --no-interaction \
    && php artisan filament:assets \
    && mkdir -p storage/logs storage/framework/cache storage/framework/sessions storage/framework/views \
    && chown -R www-data:www-data storage bootstrap/cache

RUN mkdir -p /data /var/log/supervisor && chown www-data:www-data /data

EXPOSE 80

ENTRYPOINT ["flowform-entrypoint"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
