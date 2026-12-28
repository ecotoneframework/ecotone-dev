#!/bin/bash
# Usage: entrypoint.sh web | worker <channel>... | pulse | printer
# DEMO_APP names the application directory: ticketing, storefront or ticket-printer under demo/, pulse for apps/Pulse.
set -euo pipefail

role="${1:-web}"
shift || true

case "${DEMO_APP:-}" in
    ticketing | storefront | ticket-printer)
        cd "/repo/demo/$DEMO_APP"
        php /repo/apps/Pulse/docker/pin-path-package-versions.php "$PWD"
        ;;
    pulse)
        cd /repo/apps/Pulse
        php docker/pin-path-package-versions.php
        ;;
    *)
        echo "DEMO_APP is \"${DEMO_APP:-}\", but the demo runs ticketing, storefront, ticket-printer or pulse. Set DEMO_APP to one of them in demo/docker-compose.yml." >&2
        exit 1
        ;;
esac

runtime="${DEMO_RUNTIME:-php}"
if [ "$DEMO_APP" = ticket-printer ]; then
    runtime=swoole
fi
case "$runtime" in
    php) ;;
    swoole)
        if [ "$DEMO_APP" = pulse ]; then
            export PULSE_RUNTIME=swoole
        else
            export PHP_INI_SCAN_DIR="$PHP_INI_DIR/conf.d:$PHP_INI_DIR/openswoole"
        fi
        ;;
    *)
        echo "DEMO_RUNTIME is \"$runtime\", but the demo runs on \"php\" (FrankenPHP, the default) or \"swoole\" (OpenSwoole for the applications, Swoole for Pulse). Set DEMO_RUNTIME to one of them." >&2
        exit 1
        ;;
esac

export COMPOSER=composer.pinned.json
export SYMFONY_LOCKFILE=symfony.lock

if [ ! -f vendor/autoload.php ]; then
    echo "Demo: installing $DEMO_APP's dependencies, with ecotone/* linked from /repo/packages."
    composer install --no-interaction --prefer-dist --no-scripts
elif [ composer.json -nt vendor/autoload.php ]; then
    echo "Demo: $DEMO_APP's composer.json changed since its vendor/ was installed, updating its dependencies."
    composer update --no-interaction --prefer-dist --no-scripts
    touch vendor/autoload.php
fi

if [ -z "${ECOTONE_LICENCE_KEY:-}" ]; then
    ECOTONE_LICENCE_KEY="$(php -r 'require "vendor/autoload.php"; echo Ecotone\Test\LicenceTesting::VALID_LICENCE;')"
    export ECOTONE_LICENCE_KEY
    echo "Demo: $DEMO_APP runs on Ecotone's testing licence. Set ECOTONE_LICENCE_KEY to use your own."
    case "$DEMO_APP" in
        ticketing) local_env=.env.local ;;
        storefront | ticket-printer) local_env=.env ;;
        *) local_env= ;;
    esac
    if [ -n "${ECOTONE_LICENCE_KEY_FILE:-}" ]; then
        printf '%s' "$ECOTONE_LICENCE_KEY" > "$ECOTONE_LICENCE_KEY_FILE"
    fi
    if [ -n "$local_env" ]; then
        touch "$local_env"
        next_env="$(mktemp "$local_env.XXXXXX")"
        grep -v '^ECOTONE_LICENCE_KEY=' "$local_env" > "$next_env" || true
        echo "ECOTONE_LICENCE_KEY=$ECOTONE_LICENCE_KEY" >> "$next_env"
        mv "$next_env" "$local_env"
    fi
fi

install_importmap() {
    local deadline=$(( $(date +%s) + 150 )) attempt=1
    until php -d default_socket_timeout=20 bin/console importmap:install; do
        if [ "$(date +%s)" -ge "$deadline" ]; then
            echo "Demo: $DEMO_APP could not download its JavaScript packages (importmap:install) from cdn.jsdelivr.net after about 150 seconds of attempts; the last error is above. Check that the container reaches https://cdn.jsdelivr.net, then restart it." >&2
            return 1
        fi
        echo "Demo: $DEMO_APP's importmap:install attempt $attempt failed, retrying in 3 seconds, for up to $(( deadline - $(date +%s) )) more seconds."
        attempt=$(( attempt + 1 ))
        sleep 3
    done
}

if [ "$DEMO_APP" = pulse ]; then
    # Pulse's state lives as long as the container: its database on the demo's PostgreSQL starts empty each time.
    php -r '$admin = new PDO("pgsql:host=postgres;port=5432;dbname=postgres", "ecotone", "secret"); $admin->exec("DROP DATABASE IF EXISTS pulse WITH (FORCE)"); $admin->exec("CREATE DATABASE pulse");'
    install_importmap
    export DEMO_PUBLIC_DIR="$PWD/public"
    export PULSE_PUBLIC_DIR="$PWD/public"
    exec /repo/apps/Pulse/docker/entrypoint.sh run
fi

if [ "$DEMO_APP" = ticket-printer ]; then
    if [ "$role" != printer ]; then
        exec "$role" "$@"
    fi
    if ! php -r 'exit(extension_loaded("openswoole") ? 0 : 1);'; then
        echo "Demo: the ticket printer consumes on OpenSwoole coroutines, but this PHP has no OpenSwoole extension loaded. Build the image again (docker compose -f demo/docker-compose.yml build), which installs it into $PHP_INI_DIR/swoole." >&2
        exit 1
    fi
    run_dir=/tmp/demo-workers
    mkdir -p "$run_dir"
    rm -f "$run_dir"/*.pid
    coroutines="${TICKET_PRINTER_COROUTINES:-8}"
    echo "Demo: the ticket printer consumes ticket_printer on $coroutines OpenSwoole coroutines."
    child=
    trap '[ -n "$child" ] && kill -TERM "$child" 2>/dev/null; exit 0' TERM INT
    while true; do
        php bin/console ecotone:run ticket_printer --coroutines="$coroutines" --executionTimeLimit=3600000 --memoryLimit=256 &
        child=$!
        echo "$child" > "$run_dir/ticket_printer.pid"
        wait "$child" || echo "Demo: the consumer of ticket_printer stopped, restarting it in 2 seconds." >&2
        sleep 2
    done
fi

if [ "$DEMO_APP" = ticketing ]; then
    console=(php bin/console)
    prepare() {
        "${console[@]}" doctrine:migrations:migrate --no-interaction --allow-no-migration
        "${console[@]}" messenger:setup-transports
        "${console[@]}" ecotone:migration:database:setup --initialize
        "${console[@]}" ecotone:projection:init --all
    }
else
    console=(php artisan)
    mkdir -p storage/app storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache
    prepare() {
        "${console[@]}" package:discover
        "${console[@]}" migrate --force
        "${console[@]}" ecotone:migration:database:setup --initialize
        "${console[@]}" ecotone:projection:init --all
    }
fi

case "$role" in
    web)
        if [ "$DEMO_APP" = ticketing ]; then
            find "var/cache/${APP_ENV:-dev}/ecotone/jms/metadata" -type f -delete 2>/dev/null || true
            if [ -d "var/cache/${APP_ENV:-dev}" ] && [ /repo/demo/composable/ticket-printer.json -nt "var/cache/${APP_ENV:-dev}" ]; then
                echo "Demo: demo/composable/ticket-printer.json changed since ticketing's cache was built, clearing var/cache/${APP_ENV:-dev} so ticketing reads the ticket printer's new configuration."
                rm -rf "var/cache/${APP_ENV:-dev}"
            fi
            install_importmap
        fi
        deadline=$(( $(date +%s) + 60 ))
        prepare_log=/tmp/demo-prepare.log
        attempt=1
        until prepare >"$prepare_log" 2>&1; do
            if [ "$(date +%s)" -ge "$deadline" ]; then
                cat "$prepare_log" >&2
                echo "Demo: $DEMO_APP could not set up its database tables within 60 seconds. The last attempt failed with the error above: fix a broken migration, licence or PHP error it names, or, when it is a connection error, check that postgres is healthy (docker compose -f demo/docker-compose.yml ps postgres) and the connection settings in demo/docker-compose.yml, then restart the container." >&2
                exit 1
            fi
            echo "Demo: $DEMO_APP is waiting to set up its database tables, attempt $attempt failed. Retrying in 2 seconds, for up to $(( deadline - $(date +%s) )) more seconds; the last error is printed if it gives up."
            attempt=$(( attempt + 1 ))
            sleep 2
        done
        cat "$prepare_log"
        commands="$("${console[@]}" list --raw)"
        if grep -q '^demo:seed\b' <<<"$commands"; then
            "${console[@]}" demo:seed
            echo "Demo: $DEMO_APP seeded its demo data."
        fi
        export DEMO_PUBLIC_DIR="$PWD/public"
        if [ "$runtime" = swoole ] && [ "$DEMO_APP" = ticketing ]; then
            echo "Demo: ticketing is served by OpenSwoole on ${DEMO_SWOOLE_WORKERS:-4} workers."
            exec php bin/openswoole-server.php
        fi
        if [ "$runtime" = swoole ]; then
            echo "Demo: storefront is served by Laravel Octane on OpenSwoole on ${DEMO_SWOOLE_WORKERS:-4} workers."
            rm -f storage/logs/octane-server-state.json
            # Octane starts one task worker per CPU core unless told otherwise: 24 idle copies of the application on a
            # 24 core machine. The demo uses none of them.
            exec php artisan octane:start --server=swoole --host=0.0.0.0 --port="${DEMO_HTTP_PORT:-8080}" --workers="${DEMO_SWOOLE_WORKERS:-4}" --task-workers=2 --max-requests=0
        fi
        exec frankenphp run --config /etc/caddy/Caddyfile
        ;;
    worker)
        if [ "$#" -eq 0 ]; then
            echo "Demo: the worker role needs the channels to consume, for example: entrypoint.sh worker ticketing ticketing_async." >&2
            exit 1
        fi
        run_dir=/tmp/demo-workers
        mkdir -p "$run_dir"
        rm -f "$run_dir"/*.pid
        pids=()
        stopping=0
        trap 'stopping=1; kill -TERM "${pids[@]}" 2>/dev/null || true' TERM INT
        for channel in "$@"; do
            (
                child=
                trap '[ -n "$child" ] && kill -TERM "$child" 2>/dev/null; exit 0' TERM INT
                while true; do
                    "${console[@]}" ecotone:run "$channel" --executionTimeLimit=3600000 --memoryLimit=256 &
                    child=$!
                    echo "$child" > "$run_dir/$channel.pid"
                    wait "$child" || echo "Demo: the consumer of $channel stopped, restarting it in 2 seconds." >&2
                    sleep 2
                done
            ) &
            pids+=("$!")
        done
        status=0
        wait -n "${pids[@]}" || status=$?
        kill -TERM "${pids[@]}" 2>/dev/null || true
        wait || true
        if [ "$stopping" = 1 ]; then
            exit 0
        fi
        exit "$(( status == 0 ? 1 : status ))"
        ;;
    *)
        exec "$role" "$@"
        ;;
esac
