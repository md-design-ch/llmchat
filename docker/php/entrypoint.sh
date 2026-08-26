#!/bin/sh
set -eu

cd /app
app_environment="${APP_ENV:-prod}"

if [ "$app_environment" = "prod" ]; then
    if [ ! -f vendor/autoload.php ]; then
        APP_ENV=prod APP_DEBUG=0 composer install --no-dev --prefer-dist --no-interaction --no-progress --optimize-autoloader
    fi
else
    composer install --prefer-dist --no-interaction --no-progress
fi

mkdir -p var/cache var/log var/uploads
chown -R www-data:www-data var

if [ -n "${DATABASE_URL:-}" ]; then
    php bin/wait-for-database.php "${DATABASE_WAIT_TIMEOUT:-60}"
fi

if [ "${RUN_MIGRATIONS:-0}" = "1" ]; then
    php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
fi

if [ "$app_environment" = "prod" ]; then
    APP_ENV=prod APP_DEBUG=0 php bin/console cache:clear --no-interaction
else
    php bin/console cache:clear --no-warmup --no-interaction
fi

# Console commands run as root during container startup and recreate cache directories. PHP-FPM
# serves requests as www-data and Doctrine may still need to write lazy proxies there, so restore
# ownership after the final cache warmup rather than only before it.
chown -R www-data:www-data var

exec "$@"
