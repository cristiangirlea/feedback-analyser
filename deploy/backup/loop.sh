#!/bin/sh
# Runs backup.sh once a day at BACKUP_AT (UTC, HH:MM), or as soon as the service is up after that
# time on a day with no dump yet. health.sh reads the two marker files this writes.
set -eu

at="${BACKUP_AT:-03:15}"
dir="${BACKUP_DIR:-/backups}"
retry_seconds=600

minutes() {
  hours="${1%:*}"
  rest="${1#*:}"
  echo $((${hours#0} * 60 + ${rest#0}))
}

case "$at" in
  [0-1][0-9]:[0-5][0-9] | 2[0-3]:[0-5][0-9]) ;;
  *) echo "backup: BACKUP_AT must be HH:MM, got: $at" >&2; exit 1 ;;
esac
target="$(minutes "$at")"

trap 'exit 0' TERM INT
echo "backup: a dump every day from $at UTC, keeping ${BACKUP_KEEP:-14}"
last_try=0
while true; do
  touch /tmp/backup-alive
  today="$(date -u +%Y%m%d)"
  now="$(minutes "$(date -u +%H:%M)")"
  if [ "$now" -ge "$target" ] && [ $(($(date +%s) - last_try)) -ge "$retry_seconds" ] \
    && ! ls "$dir"/*-"$today"T*.dump >/dev/null 2>&1; then
    last_try="$(date +%s)"
    # 75 is a restore or another backup holding the lock: not a failure, tried again later.
    status=0
    backup.sh || status=$?
    case "$status" in
      0) rm -f /tmp/backup-failed ;;
      75) ;;
      *) touch /tmp/backup-failed ;;
    esac
  fi
  sleep 30 &
  wait $!
done
