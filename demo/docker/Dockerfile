# Build from the repository root, because the demo applications resolve the Ecotone packages from ./packages:
#   docker compose -f demo/docker-compose.yml build

FROM dunglas/frankenphp:1-php8.5-bookworm

RUN install-php-extensions amqp pdo_pgsql pdo_sqlite sockets intl zip pcntl opcache rdkafka redis opentelemetry

# OpenSwoole serves ticketing and storefront when DEMO_RUNTIME=swoole, and Swoole serves Pulse, whose coroutines wait
# on PostgreSQL queries, which needs Swoole built with --enable-swoole-pgsql. Each is loaded only when its ini directory
# is added (demo/docker/entrypoint.sh adds the OpenSwoole one, apps/Pulse/docker/entrypoint.sh the Swoole one).
ARG OPENSWOOLE_VERSION=26.2.0
RUN apt-get update && apt-get install -y --no-install-recommends libbrotli-dev && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions openswoole-${OPENSWOOLE_VERSION} \
    && mkdir "$PHP_INI_DIR/openswoole" \
    && mv "$PHP_INI_DIR/conf.d/"*openswoole*.ini "$PHP_INI_DIR/openswoole/"
ARG SWOOLE_VERSION=6.2.6
# Each compiler job takes about 200 MB; all cores at once is what a laptop running other containers cannot spare.
ARG SWOOLE_BUILD_JOBS=4
RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev libssl-dev $PHPIZE_DEPS \
    && curl -fsSL "https://pecl.php.net/get/swoole-${SWOOLE_VERSION}.tgz" | tar xz -C /tmp \
    && cd "/tmp/swoole-${SWOOLE_VERSION}" \
    && phpize && ./configure --enable-sockets --enable-openssl --enable-swoole-pgsql && make -j"${SWOOLE_BUILD_JOBS}" && make install \
    && cd / && rm -rf "/tmp/swoole-${SWOOLE_VERSION}" /var/lib/apt/lists/* \
    && mkdir "$PHP_INI_DIR/swoole" \
    && printf 'extension=swoole.so\n' > "$PHP_INI_DIR/swoole/swoole.ini"

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

ENV COMPOSER_HOME=/tmp/composer \
    XDG_CONFIG_HOME=/tmp/xdg/config \
    XDG_DATA_HOME=/tmp/xdg/data \
    DEMO_HTTP_PORT=8080

RUN printf 'opcache.enable_cli=0\nopcache.validate_timestamps=1\nopcache.revalidate_freq=0\nmemory_limit=512M\n' > "$PHP_INI_DIR/conf.d/zz-demo.ini"

COPY demo/docker/Caddyfile /etc/caddy/Caddyfile

EXPOSE 8080

ENTRYPOINT ["/repo/demo/docker/entrypoint.sh"]
