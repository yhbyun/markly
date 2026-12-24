#!/bin/sh
# Shared by the web, queue and scheduler containers, which mount one volume on /app/storage
# (the SQLite database and the screenshots).
set -e

mkdir -p storage/app/private/thumbnails storage/logs

# Only one container migrates (the web one sets RUN_MIGRATIONS=1).
if [ "$RUN_MIGRATIONS" = "1" ]; then
    ./app migrate --force
fi

exec "$@"
