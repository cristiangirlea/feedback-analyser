#!/bin/sh
# Caches are built here, not in the image, because they capture the
# environment the container starts with. Migrations run only where
# MIGRATE_ON_START=1, which one container or a one-off run sets, so
# two replicas never migrate at once.
set -e

php artisan config:cache
php artisan route:cache
php artisan event:cache
if [ "${MIGRATE_ON_START:-0}" = "1" ]; then
    php artisan migrate --force
fi

exec "$@"
