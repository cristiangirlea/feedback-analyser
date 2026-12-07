#!/bin/sh
# Migrations run only where MIGRATE_ON_START=1, which one container or a
# one-off run sets, so two replicas never migrate at once. They run first, in
# a step of their own, as the role that owns the tables. That role's
# credentials are then dropped from the environment, before the caches are
# built and before the server or the worker starts: no process that serves
# holds them, and the cached configuration does not carry them.
#
# The caches are built here, not in the image, because they capture the
# environment the container starts with. A cache left by an earlier start of
# this container is removed first: it was built without the owning role, and
# a migration that read it could not sign in.
set -e

# At the paths the framework will read, which a setting can move.
rm -f "${APP_CONFIG_CACHE:-bootstrap/cache/config.php}" "${APP_ROUTES_CACHE:-bootstrap/cache/routes-v7.php}" "${APP_EVENTS_CACHE:-bootstrap/cache/events.php}"

if [ "${MIGRATE_ON_START:-0}" = "1" ]; then
    php artisan migrate --database=migration --force
fi

unset DB_MIGRATION_URL DB_MIGRATION_USERNAME DB_MIGRATION_PASSWORD

php artisan config:cache
php artisan route:cache
php artisan event:cache

# A heartbeat left by a worker that ran here before says nothing about the one that starts now.
rm -f "${QUEUE_HEARTBEAT_FILE:-/tmp/feedback-worker-heartbeat}"

exec "$@"
