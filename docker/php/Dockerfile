FROM php:8.5.12-fpm-bookworm
ENV COMPOSER_ALLOW_SUPERUSER=1
RUN apt-get update && apt-get install -y --no-install-recommends git unzip libicu-dev libpq-dev && docker-php-ext-install intl pdo_pgsql && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/tmp/composer-cache \
    COMPOSER_CACHE_DIR=/tmp/composer-cache \
    composer install --no-dev --prefer-dist --no-interaction --no-progress --no-scripts
COPY . .
RUN install -m 0644 .env.example .env \
    && composer dump-autoload --classmap-authoritative --no-dev \
    && mkdir -p var/cache var/log var/uploads \
    && chown -R www-data:www-data var
COPY docker/php/production.ini /usr/local/etc/php/conf.d/production.ini
COPY docker/php/pool.conf /usr/local/etc/php-fpm.d/zz-chat.conf
COPY docker/php/entrypoint.sh /usr/local/bin/chat-entrypoint
RUN chmod +x /usr/local/bin/chat-entrypoint
ENTRYPOINT ["chat-entrypoint"]
CMD ["php-fpm"]
