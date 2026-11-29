#!/bin/bash
set -e

PULSE_RUN_DIR="${PULSE_RUN_DIR:-/tmp/pulse-run}"

prepare_application_secret() {
    if [ -z "${APP_SECRET:-}" ] && [ -n "${APP_SECRET_FILE:-}" ]; then
        if [ ! -r "$APP_SECRET_FILE" ]; then
            echo "APP_SECRET_FILE points to $APP_SECRET_FILE, which cannot be read. Mount the secret at that path, or unset APP_SECRET_FILE." >&2
            exit 1
        fi
        APP_SECRET="$(cat "$APP_SECRET_FILE")"
    fi
    if [ -z "${APP_SECRET:-}" ]; then
        APP_SECRET="$(head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n')"
        echo "Pulse: APP_SECRET is not set, so one was generated for the lifetime of this container (Pulse signs nothing with it)." >&2
    fi
    export APP_SECRET
}

setup_tables() {
    command="php bin/console ecotone:migration:database:setup --initialize"
    deadline=$(( $(date +%s) + 30 ))
    delay=1
    while ! $command; do
        if [ "$(date +%s)" -ge "$deadline" ]; then
            host="$(printf '%s' "$PULSE_TRANSPORT_DSN" | sed -e 's#^[^:]*://##' -e 's#[/?].*$##' -e 's#^.*@##' -e 's#:.*$##')"
            echo "Pulse could not create its tables on the internal SQLite database or on the database \"${host:-the sqlite file}\" from PULSE_TRANSPORT_DSN. Check that the database is reachable and the user may create tables, or run manually: $command" >&2
            exit 1
        fi
        sleep "$delay"
        delay=$(( delay < 4 ? delay * 2 : 4 ))
    done
}

prepare() {
    rm -rf var/cache/*
    php bin/console cache:warmup
    php bin/console ecotone:pulse:setup
    setup_tables
}

keep_running() {
    label="$1"
    shift
    stopping=0
    child=
    rapid=0
    delay=1
    minimum_uptime="${PULSE_RESTART_MIN_UPTIME_SECONDS:-10}"
    maximum_rapid="${PULSE_RESTART_MAX_RAPID:-5}"
    trap 'stopping=1; [ -n "$child" ] && kill -TERM "$child" 2>/dev/null' TERM INT
    while true; do
        started=$(date +%s)
        "$@" &
        child=$!
        echo "$child" > "$PULSE_RUN_DIR/$label.pid"
        status=0
        wait "$child" || status=$?
        if [ "$stopping" = 1 ]; then
            wait "$child" 2>/dev/null || true
            exit 0
        fi
        if [ "$status" -ne 0 ]; then
            exit "$status"
        fi
        if [ $(( $(date +%s) - started )) -ge "$minimum_uptime" ]; then
            rapid=0
            delay=1
            continue
        fi
        rapid=$(( rapid + 1 ))
        if [ "$rapid" -ge "$maximum_rapid" ]; then
            echo "Pulse is stopping: \"$*\" exited cleanly $rapid times in a row, each within ${minimum_uptime}s of starting, so restarting it again would not help. Check its limits (PULSE_WORKER_TIME_LIMIT_MS, PULSE_WORKER_MEMORY_LIMIT) and its log above." >&2
            exit 1
        fi
        echo "Pulse restarts \"$*\" in ${delay}s ($rapid of $maximum_rapid quick clean exits)." >&2
        sleep "$delay" &
        child=$!
        wait "$child" || true
        if [ "$stopping" = 1 ]; then
            exit 0
        fi
        delay=$(( delay * 2 > 30 ? 30 : delay * 2 ))
    done
}

use_runtime() {
    runtime="${PULSE_RUNTIME:-php}"
    if [ "$runtime" = swoole ] && ! php -r 'exit(extension_loaded("openswoole") ? 0 : 1);'; then
        echo "PULSE_RUNTIME is \"swoole\", but this PHP has no OpenSwoole extension loaded. Install and enable ext-openswoole in the image, or unset PULSE_RUNTIME to serve Pulse with FrankenPHP." >&2
        exit 1
    fi
}

run_pulse() {
    stopping=0
    pids=()
    trap 'stopping=1; kill -TERM "${pids[@]}" 2>/dev/null' TERM INT
    mkdir -p "$PULSE_RUN_DIR"
    rm -f "$PULSE_RUN_DIR"/*.pid
    prepare
    if [ "$stopping" = 1 ]; then
        exit 0
    fi
    php bin/console ecotone:pulse:banner >&2
    if [ "$runtime" = swoole ]; then
        php bin/openswoole-server.php &
    else
        frankenphp run --config /etc/caddy/Caddyfile &
    fi
    pids+=($!)
    reply_channels=()
    index=0
    while IFS= read -r channel; do
        [ -z "$channel" ] && continue
        label="consumer.$index"
        reply_channels+=("$label=$channel")
        if [ "$runtime" = swoole ]; then
            keep_running "$label" php bin/console ecotone:run "$channel" \
                --coroutines="${PULSE_CONSUMER_COROUTINES:-6}" \
                --memoryLimit="${PULSE_WORKER_MEMORY_LIMIT:-256}" \
                --executionTimeLimit="${PULSE_WORKER_TIME_LIMIT_MS:-3600000}" &
        else
            keep_running "$label" php bin/console ecotone:run "$channel" \
                --memoryLimit="${PULSE_WORKER_MEMORY_LIMIT:-256}" \
                --executionTimeLimit="${PULSE_WORKER_TIME_LIMIT_MS:-3600000}" &
        fi
        pids+=($!)
        index=$(( index + 1 ))
    done < <(php bin/console ecotone:pulse:reply-channels)
    keep_running refresh php bin/console ecotone:pulse:refresh &
    pids+=($!)
    php bin/console ecotone:pulse:doctor >&2 || echo "Pulse: ecotone:pulse:doctor found problems, see above. Pulse keeps running, because a service that is down is what it exists to show." >&2
    status=0
    wait -n "${pids[@]}" || status=$?
    kill -TERM "${pids[@]}" 2>/dev/null || true
    wait || true
    if [ "$stopping" = 1 ]; then
        exit 0
    fi
    if [ "$status" = 0 ]; then
        status=1
    fi
    exit "$status"
}

case "${1:-run}" in
    run)
        prepare_application_secret
        use_runtime
        run_pulse
        ;;
    *)
        exec "$@"
        ;;
esac
