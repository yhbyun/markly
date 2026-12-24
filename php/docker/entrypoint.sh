#!/bin/sh
# Shared by the web, queue and scheduler containers. All three mount the same volume on
# /app/storage, which holds the SQLite database, the screenshots and the caches.
set -e

mkdir -p storage/app/private/thumbnails storage/framework/cache storage/framework/sessions \
    storage/framework/views storage/logs
touch "$DB_DATABASE"

# Only one container migrates (the web one sets RUN_MIGRATIONS=1).
if [ "$RUN_MIGRATIONS" = "1" ]; then
    php artisan migrate --force
fi

# Config, routes, events and views compiled once per start: the "optimize" step of the deployment docs.
php artisan optimize

exec "$@"
