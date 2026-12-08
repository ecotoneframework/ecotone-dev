<?php

declare(strict_types=1);

namespace App\Settings;

use App\Snapshot\Snapshots;
use Ecotone\Test\LicenceTesting;

final readonly class PulseSettings
{
    public const EMBEDDED_INTERNAL_DATABASE_DSN = 'pgsql://pulse@127.0.0.1:5433/pulse';
    public const TRANSPORT_CONNECTION_REFERENCE = 'pulse_transport';

    /**
     * @param array<string, Connection> $connections
     * @param array<string, ServiceRoute> $routes
     * @param array<string, string> $serviceChannels service name => channel the service consumes
     */
    public function __construct(
        public string $version,
        public bool $runsOnTestingLicence,
        public string $serviceName,
        public string $channel,
        public array $connections,
        public array $routes,
        public array $serviceChannels,
        public int $replyTimeoutSeconds,
        public int $awaitTimeoutSeconds,
        public int $refreshIntervalSeconds,
        public int $doctorBudgetSeconds,
        public int $projectionStalledAfterSeconds,
        public int $channelStalledAfterSeconds,
        public int $trackingDays,
        public string $internalDatabaseDsn,
        public QueueThresholds $queueThresholds,
        public TraceUrl $traceUrl,
        public string $servicesValue,
    ) {
    }

    public static function fromProcessEnvironment(string $projectDir): self
    {
        return self::fromEnvironment(PulseEnvironment::read(), $projectDir);
    }

    /**
     * @param array<string, mixed> $environment
     */
    public static function fromEnvironment(array $environment, string $projectDir): self
    {
        $read = static function (string $name, ?string $default = null) use ($environment): ?string {
            $value = $environment[$name] ?? null;

            return is_string($value) && trim($value) !== '' ? trim($value) : $default;
        };

        $licenceKey = $read('ECOTONE_LICENCE_KEY');
        if ($licenceKey === null) {
            throw new PulseConfigurationException('ECOTONE_LICENCE_KEY is not set, but Ecotone Pulse is an Ecotone Enterprise application and does not start without a licence. Set ECOTONE_LICENCE_KEY to your Enterprise licence key (trial: https://ecotone.tech/pricing).');
        }

        $version = $read('PULSE_VERSION');
        if ($version === null) {
            throw new PulseConfigurationException('PULSE_VERSION is not set, so Pulse cannot say which version of the image it runs. The Docker image sets it from its build argument: build with --build-arg PULSE_VERSION=<tag>, or when running outside the image set PULSE_VERSION to any non-empty value such as dev.');
        }

        $serviceName = self::name($read('PULSE_SERVICE_NAME', 'ecotone_pulse'), 'PULSE_SERVICE_NAME');
        $channel = self::name($read('PULSE_CHANNEL', 'ecotone_pulse'), 'PULSE_CHANNEL');

        $dsn = $read('PULSE_TRANSPORT_DSN');
        if ($dsn === null) {
            throw new PulseConfigurationException(sprintf(
                'PULSE_TRANSPORT_DSN is not set, so Pulse does not know which broker the services are reachable on. Set it to the broker of your services, for example amqp://guest:guest@rabbitmq:5672, redis://redis:6379, sqs:?region=eu-west-1, kafka://kafka:9092 or pgsql://user:secret@database:5432/db. The scheme selects the transport: %s.',
                'amqp://, redis://, sqs:, kafka://, pgsql://, mysql://, sqlite://'
            ));
        }

        $replyTimeout = self::seconds($read('PULSE_REPLY_TIMEOUT', '10'), 'PULSE_REPLY_TIMEOUT', 1);
        $awaitTimeout = self::seconds($read('PULSE_AWAIT_TIMEOUT', '20'), 'PULSE_AWAIT_TIMEOUT', 0);

        $refreshInterval = self::seconds($read('PULSE_REFRESH_INTERVAL', '20'), 'PULSE_REFRESH_INTERVAL', 1);
        if ($refreshInterval >= Snapshots::FRESHNESS_SECONDS) {
            throw new PulseConfigurationException(sprintf('PULSE_REFRESH_INTERVAL "%d" is not shorter than the %d seconds after which a snapshot stops counting as fresh, so pages would open on stale snapshots and the worker would not be refreshing ahead of them. Set it to a whole number of seconds between 1 and %d, for example 20, which is the default.', $refreshInterval, Snapshots::FRESHNESS_SECONDS, Snapshots::FRESHNESS_SECONDS - 1));
        }

        $doctorBudget = self::seconds($read('PULSE_DOCTOR_BUDGET_SECONDS', '8'), 'PULSE_DOCTOR_BUDGET_SECONDS', 0);
        $projectionStalledAfter = self::seconds($read('PULSE_PROJECTION_STALLED_AFTER', '300'), 'PULSE_PROJECTION_STALLED_AFTER', 1);
        $channelStalledAfter = self::seconds($read('PULSE_CHANNEL_STALLED_AFTER', '300'), 'PULSE_CHANNEL_STALLED_AFTER', 1);
        $trackingDays = self::trackingDays($read('PULSE_TRACKING_DAYS', '7'));

        $internalDatabaseDsn = $read('PULSE_INTERNAL_DATABASE_DSN', self::EMBEDDED_INTERNAL_DATABASE_DSN);
        if (preg_match('#^(pgsql|postgres|postgresql)://#i', $internalDatabaseDsn) !== 1) {
            throw new PulseConfigurationException(sprintf('PULSE_INTERNAL_DATABASE_DSN starts with "%s", which is not a PostgreSQL database. Pulse keeps its own state in PostgreSQL only: unset it to use the PostgreSQL the Pulse image runs in memory, or set it to pgsql://user:secret@host:5432/database.', preg_match('#^[^:]*:(//)?#', $internalDatabaseDsn, $scheme) === 1 ? $scheme[0] : $internalDatabaseDsn));
        }

        $connections = self::connections($environment, $dsn, $channel);
        $routes = self::routes($read('PULSE_SERVICES'), $serviceName, $channel, $connections);
        $serviceChannels = array_map(static fn (ServiceRoute $route) => $route->channel, $routes);

        return new self(
            version: $version,
            runsOnTestingLicence: $licenceKey === LicenceTesting::VALID_LICENCE,
            serviceName: $serviceName,
            channel: $channel,
            connections: $connections,
            routes: $routes,
            serviceChannels: $serviceChannels,
            replyTimeoutSeconds: $replyTimeout,
            awaitTimeoutSeconds: $awaitTimeout,
            refreshIntervalSeconds: $refreshInterval,
            doctorBudgetSeconds: $doctorBudget,
            projectionStalledAfterSeconds: $projectionStalledAfter,
            channelStalledAfterSeconds: $channelStalledAfter,
            trackingDays: $trackingDays,
            internalDatabaseDsn: $internalDatabaseDsn,
            queueThresholds: QueueThresholds::fromEnvironment($read('PULSE_QUEUE_WARNING'), $read('PULSE_QUEUE_CRITICAL')),
            traceUrl: TraceUrl::fromEnvironment($read('PULSE_TRACE_URL')),
            servicesValue: trim((string) $read('PULSE_SERVICES')),
        );
    }

    public function transportConnectionReference(): string
    {
        return self::TRANSPORT_CONNECTION_REFERENCE;
    }

    public function defaultConnection(): Connection
    {
        return $this->connections[Connection::DEFAULT];
    }

    /**
     * @return array<string>
     */
    public function modulePackages(): array
    {
        return array_values(array_unique(array_merge(...array_map(static fn (Connection $connection) => $connection->transport->modulePackages(), array_values($this->connections)))));
    }

    public function transport(): Transport
    {
        return $this->defaultConnection()->transport;
    }

    public function connectionOf(string $service): Connection
    {
        return $this->connections[$this->routes[$service]->connection];
    }

    /**
     * @return array<string, string> Ecotone channel name => destination on the broker
     */
    public function replyChannels(): array
    {
        $channels = [];
        foreach ($this->connections as $connection) {
            $channels[self::replyChannelName($connection, $this->channel)] = $connection->replyDestination;
        }

        return $channels;
    }

    public static function replyChannelName(Connection $connection, string $pulseChannel): string
    {
        if ($connection->isDefault()) {
            return $pulseChannel;
        }

        return $connection->transport->hasDestinationOfItsOwn() ? $connection->replyDestination . '.' . $connection->name : $connection->replyDestination;
    }

    /**
     * @return list<string>
     */
    private static function entries(string $services): array
    {
        $entries = [];
        $current = '';
        $quoted = false;
        $braced = false;
        foreach (str_split($services) as $character) {
            if ($character === '"') {
                $quoted = ! $quoted;
            }
            if (! $quoted && ($character === '{' || $character === '}')) {
                $braced = $character === '{';
            }
            if ($character === ',' && ! $quoted && ! $braced) {
                $entries[] = trim($current);
                $current = '';

                continue;
            }
            $current .= $character;
        }
        $entries[] = trim($current);

        return $entries;
    }

    /**
     * @return list<string>
     */
    private static function tenants(string $list, string $entry): array
    {
        $tenants = array_map('trim', explode(',', $list));
        foreach ($tenants as $tenant) {
            if (preg_match('/^[A-Za-z0-9_.-]+$/', $tenant) !== 1) {
                throw new PulseConfigurationException(sprintf('PULSE_SERVICES entry "%s{tenants=%s}" names tenant "%s", which is not a tenant name. List the tenants Pulse should ask for as "service_name{tenants=tenant_a,tenant_b}", using only letters, digits, "_", "." and "-", or remove "{tenants=...}" to ask for every tenant the service advertises.', $entry, $list, $tenant));
            }
        }
        if (count(array_unique($tenants)) !== count($tenants)) {
            throw new PulseConfigurationException(sprintf('PULSE_SERVICES entry "%s{tenants=%s}" lists a tenant twice, so Pulse would ask for it twice. List each tenant once.', $entry, $list));
        }

        return $tenants;
    }

    private static function checkDestination(string $entry, string $destination, Transport $transport): void
    {
        if ($transport === Transport::Kafka && (preg_match('/^[A-Za-z0-9._-]{1,249}$/', $destination) !== 1 || $destination === '.' || $destination === '..')) {
            throw new PulseConfigurationException(sprintf('PULSE_SERVICES entry "%s" names destination "%s", which is not a Kafka topic name. A topic uses only letters, digits, ".", "_" and "-", up to 249 characters, and is not "." or "..".', $entry, $destination));
        }
        if ($transport === Transport::Amqp && strlen($destination) > 255) {
            throw new PulseConfigurationException(sprintf('PULSE_SERVICES entry "%s" names a destination which is longer than the 255 bytes RabbitMQ allows for a queue name. Use the queue name the service consumes.', mb_substr($entry, 0, 60) . '...'));
        }
    }

    private static function name(string $value, string $variable): string
    {
        if (preg_match('/^[A-Za-z0-9_.-]+$/', $value) !== 1) {
            throw new PulseConfigurationException(sprintf('%s "%s" is not a valid name, because names are used as broker channel names. Use only letters, digits, "_", "." and "-", for example ecotone_pulse.', $variable, $value));
        }

        return $value;
    }

    private static function trackingDays(string $value): int
    {
        if (preg_match('/^\d+$/', $value) !== 1 || (int) $value < 1 || (int) $value > 365) {
            throw new PulseConfigurationException(sprintf('PULSE_TRACKING_DAYS "%s" is not a number of days, so Pulse cannot tell how far back to look for tracked rebuilds. Set it to a whole number of days from 1 to 365, for example 7, which is the default.', $value));
        }

        return (int) $value;
    }

    private static function seconds(string $value, string $variable, int $minimum): int
    {
        if (preg_match('/^\d+$/', $value) !== 1 || (int) $value < $minimum) {
            throw new PulseConfigurationException(sprintf('%s "%s" is not a number of seconds, so Pulse cannot tell how long to wait. Set it to a whole number of seconds, %d or more.', $variable, $value, $minimum));
        }

        return (int) $value;
    }

    /**
     * @param array<string, mixed> $environment
     * @return array<string, Connection>
     */
    private static function connections(array $environment, string $defaultDsn, string $pulseChannel): array
    {
        $replyOf = static fn (string $variable): string => self::name(is_string($environment[$variable] ?? null) && trim($environment[$variable]) !== '' ? trim($environment[$variable]) : $pulseChannel, $variable);

        $connections = [Connection::DEFAULT => new Connection(Connection::DEFAULT, $defaultDsn, Transport::fromDsn($defaultDsn), 'PULSE_TRANSPORT_DSN', $pulseChannel)];
        foreach ($environment as $variable => $value) {
            if (preg_match('/^PULSE_CONNECTION_([A-Z0-9]+(?:_[A-Z0-9]+)*)_DSN$/', (string) $variable, $matches) !== 1 || ! is_string($value) || trim($value) === '') {
                continue;
            }
            $name = strtolower($matches[1]);
            if ($name === Connection::DEFAULT) {
                throw new PulseConfigurationException('PULSE_CONNECTION_DEFAULT_DSN is not allowed, because the default connection is PULSE_TRANSPORT_DSN. Give the connection another name, for example PULSE_CONNECTION_LEGACY_DSN.');
            }
            $connections[$name] = new Connection($name, trim($value), Transport::fromDsn(trim($value), $variable), $variable, $replyOf(sprintf('PULSE_CONNECTION_%s_REPLY_CHANNEL', $matches[1])));
        }

        $kafka = array_keys(array_filter($connections, static fn (Connection $connection) => $connection->transport === Transport::Kafka));
        if (count($kafka) > 1) {
            throw new PulseConfigurationException(sprintf('Pulse supports one Kafka connection, but "%s" and "%s" are both Kafka. Point the services at one Kafka connection, listing every broker in its DSN (kafka://one:9092,two:9092), or run a second Pulse for the other cluster.', $kafka[0], $kafka[1]));
        }

        $replyNames = [];
        foreach ($connections as $connection) {
            $replyName = self::replyChannelName($connection, $pulseChannel);
            if (isset($replyNames[$replyName])) {
                $other = $connections[$replyNames[$replyName]];

                throw new PulseConfigurationException(sprintf('Pulse would read replies from a channel named "%s" on connections "%s" and "%s", and Pulse registers a channel name once. Give "%s" its own reply channel with PULSE_CONNECTION_%s_REPLY_CHANNEL=%s_%s, and configure its services with PulseConfiguration::withReplyChannel(\'%s_%s\').', $replyName, $other->name, $connection->name, $connection->name, strtoupper($connection->name), $pulseChannel, $connection->name, $pulseChannel, $connection->name));
            }
            $replyNames[$replyName] = $connection->name;
        }

        return $connections;
    }

    /**
     * @param array<string, Connection> $connections
     * @return array<string, ServiceRoute>
     */
    private static function routes(?string $services, string $pulseServiceName, string $pulseChannel, array $connections): array
    {
        $expectedFormat = 'PULSE_SERVICES has to list the services Pulse manages by name, optionally with the channel the service consumes, as "service_name" or "service_name:channel_name" separated by commas, for example PULSE_SERVICES=orders,billing or PULSE_SERVICES=orders:orders_channel,billing:billing_channel. A service on another broker adds "@connection" (defined with PULSE_CONNECTION_<NAME>_DSN) and a queue or topic that differs from the channel name adds "#destination": "service_name:channel_name#destination@connection".';
        if ($services === null) {
            throw new PulseConfigurationException('PULSE_SERVICES is not set, so Pulse has no services to ask for snapshots. ' . $expectedFormat);
        }

        $routes = [];
        foreach (self::entries($services) as $entry) {
            $tenants = null;
            if (preg_match('/^(.*)\{tenants=([^{}]*)\}$/', $entry, $narrowing) === 1) {
                $entry = $narrowing[1];
                $tenants = self::tenants($narrowing[2], $entry);
            } elseif (str_contains($entry, '{')) {
                throw new PulseConfigurationException(sprintf('PULSE_SERVICES entry "%s" is malformed: a "{" can only open the tenant list at the end of an entry, as "service_name{tenants=tenant_a,tenant_b}". %s', $entry, $expectedFormat));
            }
            if (preg_match('/^([^:#@",]+)(?::([^:#@",]+))?(?:#("[^"]+"|[^"@,]+))?(?:@([^:#@",]+))?$/', $entry, $parts) !== 1) {
                throw new PulseConfigurationException(sprintf('PULSE_SERVICES entry "%s" is malformed. %s', $entry, $expectedFormat));
            }

            $service = self::name(trim($parts[1]), 'PULSE_SERVICES service');
            $channel = self::name(trim(($parts[2] ?? '') !== '' ? $parts[2] : $service), 'PULSE_SERVICES channel');
            $destination = ($parts[3] ?? '') !== '' ? trim($parts[3], '"') : null;
            $connectionName = ($parts[4] ?? '') !== '' ? strtolower(trim($parts[4])) : Connection::DEFAULT;

            if (! isset($connections[$connectionName])) {
                throw new PulseConfigurationException(sprintf('PULSE_SERVICES entry "%s" names connection "%s", which is not configured. Configured connections: %s. Define it with PULSE_CONNECTION_%s_DSN, for example PULSE_CONNECTION_%s_DSN=pgsql://user:secret@host:5432/db, or remove "@%s".', $entry, $connectionName, implode(', ', array_keys($connections)), strtoupper($connectionName), strtoupper($connectionName), $parts[4]));
            }
            $connection = $connections[$connectionName];
            if ($destination !== null && ! $connection->transport->hasDestinationOfItsOwn()) {
                throw new PulseConfigurationException(sprintf('PULSE_SERVICES entry "%s" names destination "%s", but %s ties the channel to its name. Name the channel after the destination instead: "%s:%s".', $entry, $destination, $connection->transport->name, $service, $destination));
            }
            if ($destination !== null) {
                self::checkDestination($entry, $destination, $connection->transport);
            }
            $destination ??= $channel;

            if (isset($routes[$service])) {
                throw new PulseConfigurationException(sprintf('PULSE_SERVICES lists service "%s" twice, so Pulse cannot tell which channel it consumes. Keep one "%s" or "%s:channel_name" entry.', $service, $service, $service));
            }
            if ($service === $pulseServiceName) {
                throw new PulseConfigurationException(sprintf('PULSE_SERVICES lists "%s", which is the name of Pulse itself (PULSE_SERVICE_NAME). Remove it from PULSE_SERVICES, or give Pulse another name with PULSE_SERVICE_NAME.', $service));
            }
            if ($channel === $pulseChannel || $destination === $connection->replyDestination) {
                throw new PulseConfigurationException(sprintf('PULSE_SERVICES maps service "%s" to channel "%s", which is Pulse\'s own channel (PULSE_CHANNEL), so Pulse would read its own requests. Use the channel "%s" consumes, or change PULSE_CHANNEL.', $service, $channel, $service));
            }
            foreach ($routes as $other) {
                if ($other->channel === $channel) {
                    throw new PulseConfigurationException(sprintf('PULSE_SERVICES maps services "%s" and "%s" to the same channel "%s", so their replies could not be told apart. Give each service the channel it consumes.', $other->service, $service, $channel));
                }
                if ($other->connection === $connectionName && $other->destination === $destination) {
                    throw new PulseConfigurationException(sprintf('PULSE_SERVICES maps services "%s" and "%s" to the same destination "%s" on connection "%s", so their requests would reach one consumer. Give each service the queue or topic it consumes.', $other->service, $service, $destination, $connectionName));
                }
            }
            $routes[$service] = new ServiceRoute($service, $channel, $destination, $connectionName, $tenants);
        }

        return $routes;
    }

    public function transportOf(string $service): ?string
    {
        $route = $this->routes[explode('@', $service, 2)[0]] ?? null;
        $connection = $route === null ? null : ($this->connections[$route->connection] ?? null);
        if ($connection === null) {
            return null;
        }

        return 'over ' . $connection->transport->label() . ($connection->isDefault() ? '' : ' (connection ' . $connection->name . ')');
    }
}
