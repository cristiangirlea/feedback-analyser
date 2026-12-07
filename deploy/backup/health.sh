#!/bin/sh
# Healthy while the loop turns (its marker is under two minutes old), the last dump did not fail,
# and the database accepts this service's credentials.
set -eu
[ ! -e /tmp/backup-failed ]
touched="$(stat -c %Y /tmp/backup-alive)"
age=$(($(date +%s) - touched))
[ "$age" -ge 0 ] && [ "$age" -le 120 ]
# The maintenance database, so this never counts as a client of the one a restore replaces.
PGCONNECT_TIMEOUT=5 psql --dbname=postgres --no-psqlrc --tuples-only --no-align --command 'select 1' > /dev/null
