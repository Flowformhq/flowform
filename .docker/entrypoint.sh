#!/bin/sh
set -e

cd /var/www/html

mkdir -p storage/app/private storage/app/public storage/framework/cache/data \
    storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

if [ "${DB_CONNECTION:-sqlite}" = "sqlite" ]; then
    db="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    mkdir -p "$(dirname "$db")"
    [ -f "$db" ] || touch "$db"
    chown www-data:www-data "$(dirname "$db")" "$db"
fi

if [ -z "${APP_KEY:-}" ]; then
    keyfile=storage/app/.app_key
    if [ ! -s "$keyfile" ]; then
        php -r 'echo "base64:".base64_encode(random_bytes(32));' > "$keyfile"
        chmod 600 "$keyfile"
        echo "WARNING: APP_KEY was not set. Generated one and saved it to $keyfile in the storage volume." >&2
        echo "WARNING: Back it up. Without it, encrypted submissions cannot be decrypted." >&2
    fi
    APP_KEY="$(cat "$keyfile")"
    export APP_KEY
fi

if [ "${FLOWFORM_RUN_MIGRATIONS:-true}" = "true" ]; then
    php artisan migrate --force --no-interaction
    php artisan db:seed --class=FieldTypeSeeder --force --no-interaction
fi

php artisan optimize --no-interaction

chown -R www-data:www-data storage bootstrap/cache

exec "$@"
