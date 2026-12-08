# Build from the repository root, because the Ecotone packages are resolved from ./packages:
#   docker build -f apps/Pulse/Dockerfile -t ecotone-pulse .
# The published image runs the released Ecotone packages from Packagist instead:
#   docker build --build-arg PULSE_DEPENDENCIES=released --build-arg ECOTONE_VERSION=<tag> -f apps/Pulse/Dockerfile -t ecotone-pulse .

ARG PULSE_DEPENDENCIES=build

FROM dunglas/frankenphp:1-php8.5-bookworm AS base

ARG PULSE_VERSION=dev

RUN install-php-extensions amqp rdkafka redis pdo_pgsql pdo_mysql pdo_sqlite sockets pcntl intl opcache zip

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    PULSE_VERSION=${PULSE_VERSION} \
    PULSE_HTTP_PORT=8080 \
    XDG_DATA_HOME=/app/var/xdg/data \
    XDG_CONFIG_HOME=/app/var/xdg/config

# Swoole serves Pulse when PULSE_RUNTIME=swoole. It is compiled with --enable-swoole-pgsql, so a coroutine waits on a
# PostgreSQL query instead of stopping the others, and is loaded only with that runtime (docker/entrypoint.sh).
FROM base AS swoole

ARG SWOOLE_VERSION=6.2.6
# Each compiler job takes about 200 MB; all cores at once is what a laptop running other containers cannot spare.
ARG SWOOLE_BUILD_JOBS=4

RUN apt-get update \
    && apt-get install -y --no-install-recommends $PHPIZE_DEPS libpq-dev libssl-dev \
    && curl -fsSL "https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz" | tar xz -C /tmp \
    && cd "/tmp/swoole-${SWOOLE_VERSION}" \
    && phpize \
    && ./configure --enable-sockets --enable-openssl --enable-swoole-pgsql \
    && make -j"${SWOOLE_BUILD_JOBS}" \
    && mkdir /swoole \
    && cp modules/swoole.so /swoole/swoole.so

FROM base AS build

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /build
COPY packages ./packages
COPY apps/Pulse ./apps/Pulse

WORKDIR /build/apps/Pulse

ENV COMPOSER=composer.pinned.json

RUN --mount=type=secret,id=composer_auth \
    php docker/pin-path-package-versions.php --copy \
    && COMPOSER_AUTH="$(cat /run/secrets/composer_auth 2>/dev/null || true)" COMPOSER_ALLOW_SUPERUSER=1 composer update --no-dev --no-interaction --no-scripts --prefer-dist --no-autoloader \
    && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --no-dev --classmap-authoritative --no-scripts

RUN sh docker/with-build-env.sh php bin/console importmap:install \
    && sh docker/with-build-env.sh php bin/console asset-map:compile \
    && rm -rf var

FROM build AS released

ARG ECOTONE_VERSION=

ENV COMPOSER=composer.released.json

RUN --mount=type=secret,id=composer_auth \
    php docker/use-released-packages.php "$ECOTONE_VERSION" \
    && rm -rf vendor composer.pinned.json composer.pinned.lock \
    && COMPOSER_AUTH="$(cat /run/secrets/composer_auth 2>/dev/null || true)" COMPOSER_ALLOW_SUPERUSER=1 composer update --no-dev --no-interaction --no-scripts --prefer-dist --no-autoloader \
    && COMPOSER_ALLOW_SUPERUSER=1 composer dump-autoload --no-dev --classmap-authoritative --no-scripts

FROM ${PULSE_DEPENDENCIES} AS dependencies

FROM base AS runtime

# Pulse keeps its own state in a PostgreSQL that docker/entrypoint.sh starts inside the container, in memory, and that
# is gone with the container. Debian's package would create and start a cluster of its own: it is told not to.
RUN mkdir -p /etc/postgresql-common/createcluster.d \
    && printf 'create_main_cluster = false\n' > /etc/postgresql-common/createcluster.d/pulse.conf \
    && apt-get update \
    && apt-get install -y --no-install-recommends postgresql-15 libstdc++6 \
    && rm -rf /var/lib/apt/lists/* /etc/postgresql/15 /var/lib/postgresql/15

ENV PATH=/usr/lib/postgresql/15/bin:$PATH

COPY --from=swoole /swoole/swoole.so /tmp/swoole.so
RUN mv /tmp/swoole.so "$(php-config --extension-dir)/swoole.so" \
    && mkdir "$PHP_INI_DIR/swoole" \
    && printf 'extension=swoole.so\n' > "$PHP_INI_DIR/swoole/swoole.ini"

WORKDIR /app

COPY --from=dependencies /build/apps/Pulse /app
COPY apps/Pulse/docker/Caddyfile /etc/caddy/Caddyfile
COPY apps/Pulse/docker/entrypoint.sh /usr/local/bin/pulse-entrypoint

RUN mkdir -p var/cache var/log var/xdg/data var/xdg/config \
    && chown -R www-data:www-data var \
    && chmod +x /usr/local/bin/pulse-entrypoint \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && printf 'opcache.enable_cli=1\nopcache.validate_timestamps=0\n' > "$PHP_INI_DIR/conf.d/zz-pulse.ini"

USER www-data

EXPOSE 8080

HEALTHCHECK --interval=5s --timeout=5s --start-period=30s --retries=3 \
    CMD php -r 'exit(@file_get_contents("http://127.0.0.1:" . (getenv("PULSE_HTTP_PORT") ?: "8080") . "/healthz") === "ok" ? 0 : 1);'

ENTRYPOINT ["pulse-entrypoint"]
CMD ["run"]
