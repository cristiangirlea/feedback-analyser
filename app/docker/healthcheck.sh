#!/bin/sh
# The container health check. The web process answers a ping on its FastCGI port.
# A queue worker listens nowhere: every turn of its loop touches a file, and the
# worker is healthy while that file is younger than QUEUE_HEARTBEAT_MAX_AGE
# seconds. A worker that hangs, or is stopped, goes quiet and turns unhealthy.
process="${HEALTHCHECK_PROCESS:-$(cat /proc/1/comm 2>/dev/null)}"

case "$process" in
    php-fpm*)
        SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET \
            cgi-fcgi -bind -connect "${FPM_LISTEN:-127.0.0.1:9000}" | grep -q pong || exit 1
        ;;
    *)
        heartbeat="${QUEUE_HEARTBEAT_FILE:-/tmp/feedback-worker-heartbeat}"
        max_age="${QUEUE_HEARTBEAT_MAX_AGE:-120}"

        touched="$(stat -c %Y "$heartbeat" 2>/dev/null)" || exit 1
        age=$(($(date +%s) - touched))
        # A heartbeat from the future (the clock was set back) proves nothing, so it counts as stale.
        [ "$age" -ge 0 ] && [ "$age" -le "$max_age" ] || exit 1
        ;;
esac
