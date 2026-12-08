#!/bin/bash
set -e

PULSE_RUN_DIR="${PULSE_RUN_DIR:-/tmp/pulse-run}"
internal_database_pid=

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
            echo "Pulse could not create its tables on its internal PostgreSQL database or on the database \"${host:-the sqlite file}\" from PULSE_TRANSPORT_DSN. Check that the database is reachable and the user may create tables, or run manually: $command" >&2
            exit 1
        fi
        sleep "$delay"
        delay=$(( delay < 4 ? delay * 2 : 4 ))
    done
}

# Without PULSE_INTERNAL_DATABASE_DSN, Pulse keeps its state in a PostgreSQL of its own, started here on a fresh data
# directory in memory (/dev/shm) and without durability (fsync, synchronous_commit and full_page_writes off): it holds
# only what Pulse collects, which is gone with the container and collected again by the next one.
start_internal_database() {
    if [ -n "${PULSE_INTERNAL_DATABASE_DSN:-}" ] || [ -n "${PULSE_INTERNAL_DATABASE_DSN_FILE:-}" ]; then
        return
    fi
    if ! command -v initdb > /dev/null; then
        echo "PULSE_INTERNAL_DATABASE_DSN is not set and this image has no PostgreSQL to run one inside the container. Run the Pulse image, or set PULSE_INTERNAL_DATABASE_DSN to a PostgreSQL database Pulse may create tables in." >&2
        exit 1
    fi
    data="${PULSE_INTERNAL_DATABASE_DIR:-}"
    if [ -z "$data" ]; then
        free_kilobytes="$(df -Pk /dev/shm 2> /dev/null | awk 'NR == 2 { print $4 }')"
        if [ -w /dev/shm ] && [ "${free_kilobytes:-0}" -ge 262144 ]; then
            data=/dev/shm/pulse-postgres
        else
            data=/tmp/pulse-postgres
            echo "Pulse: /dev/shm has less than 256 MB free ($(( ${free_kilobytes:-0} / 1024 )) MB), so the internal PostgreSQL keeps its data in $data on the container's disk instead of in memory. Give the container more shared memory to keep it in memory: shm_size: 512m in Compose, --shm-size=512m with docker run." >&2
        fi
    fi
    rm -rf "$data"
    mkdir -p "$data"
    chmod 700 "$data"
    if ! initdb -D "$data" -U pulse --auth=trust --encoding=UTF8 --no-sync --no-instructions > /tmp/pulse-initdb.log 2>&1; then
        cat /tmp/pulse-initdb.log >&2
        echo "Pulse could not create its internal PostgreSQL database in $data, see the error above. Make $data writable by the user Pulse runs as, or set PULSE_INTERNAL_DATABASE_DIR to a directory that is." >&2
        exit 1
    fi
    postgres -D "$data" \
        -c listen_addresses=127.0.0.1 -c port=5433 -c unix_socket_directories="$data" \
        -c fsync=off -c synchronous_commit=off -c full_page_writes=off \
        -c shared_buffers="${PULSE_INTERNAL_DATABASE_SHARED_BUFFERS:-64MB}" -c max_connections=200 \
        -c log_min_messages=warning -c log_checkpoints=off &
    internal_database_pid=$!
    deadline=$(( $(date +%s) + 30 ))
    until pg_isready -q -h 127.0.0.1 -p 5433; do
        if ! kill -0 "$internal_database_pid" 2> /dev/null || [ "$(date +%s)" -ge "$deadline" ]; then
            echo "Pulse's internal PostgreSQL did not start within 30 seconds, see its log above." >&2
            exit 1
        fi
        sleep 0.2
    done
    createdb -h 127.0.0.1 -p 5433 -U pulse pulse
    export PULSE_INTERNAL_DATABASE_DSN="pgsql://pulse@127.0.0.1:5433/pulse"
}

stop_internal_database() {
    if [ -n "$internal_database_pid" ]; then
        kill -INT "$internal_database_pid" 2> /dev/null || true
        wait "$internal_database_pid" 2> /dev/null || true
        internal_database_pid=
    fi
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
    if [ "$runtime" = swoole ]; then
        if [ -d "$PHP_INI_DIR/swoole" ]; then
            export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-$PHP_INI_DIR/conf.d}:$PHP_INI_DIR/swoole"
        fi
        if ! php -r 'exit(extension_loaded("swoole") && defined("SWOOLE_HOOK_PDO_PGSQL") ? 0 : 1);'; then
            echo "PULSE_RUNTIME is \"swoole\", but this PHP has no Swoole extension built with --enable-swoole-pgsql, which lets a coroutine wait on the PostgreSQL Pulse keeps its state in. The Pulse image has it; in an image of your own, build Swoole 5.1 or newer with --enable-swoole-pgsql (OpenSwoole cannot do this). Or unset PULSE_RUNTIME to serve Pulse with FrankenPHP." >&2
            exit 1
        fi
    fi
}

run_pulse() {
    stopping=0
    pids=()
    trap 'stopping=1; kill -TERM "${pids[@]}" 2>/dev/null' TERM INT
    mkdir -p "$PULSE_RUN_DIR"
    rm -f "$PULSE_RUN_DIR"/*.pid
    start_internal_database
    prepare
    if [ "$stopping" = 1 ]; then
        stop_internal_database
        exit 0
    fi
    php bin/console ecotone:pulse:banner >&2
    if [ "$runtime" = swoole ]; then
        php bin/swoole-server.php &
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
    wait -n "${pids[@]}" ${internal_database_pid:+"$internal_database_pid"} || status=$?
    kill -TERM "${pids[@]}" 2>/dev/null || true
    wait "${pids[@]}" 2>/dev/null || true
    stop_internal_database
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
