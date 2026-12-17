<?php

declare(strict_types=1);

namespace Test\Ecotone\Redis\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Redis\RedisBackedMessageChannelBuilder;
use Ecotone\Api\Redis\RedisConnectionFactory;
use Redis;
use Test\Ecotone\Redis\ConnectionTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ApplicationConnectionLifetimeTest extends ConnectionTestCase
{
    public function test_a_discarded_application_releases_its_redis_connection(): void
    {
        gc_collect_cycles();
        $connectionsBefore = $this->identifiersOfOpenConnections();

        for ($application = 1; $application <= 3; $application++) {
            $ecotoneLite = $this->bootstrapApplication();

            $ecotoneLite->sendCommandWithRouting('order.place', "order-{$application}");
            $ecotoneLite->run('orders');
            $this->assertSame(["order-{$application}"], $ecotoneLite->sendQueryWithRouting('order.placed'));

            $ecotoneLite = null;
            gc_collect_cycles();
        }

        $this->assertConnectionsOpenedSinceSettleAt(0, $connectionsBefore);
    }

    private function bootstrapApplication(): FlowTestSupport
    {
        $handler = new class () {
            private array $placed = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $orderId): void
            {
                $this->placed[] = $orderId;
            }

            #[QueryHandler('order.placed')]
            public function placed(): array
            {
                return $this->placed;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            containerOrAvailableServices: [$handler, RedisConnectionFactory::class => self::getConnection()],
            extensionObjects: [RedisBackedMessageChannelBuilder::create('orders')],
            enabledModules: [ModulePackageList::REDIS_PACKAGE],
        );
    }

    private function assertConnectionsOpenedSinceSettleAt(int $expected, array $connectionsBefore): void
    {
        $deadline = microtime(true) + 5;
        while (($openedSince = count(array_diff($this->identifiersOfOpenConnections(), $connectionsBefore))) !== $expected && microtime(true) < $deadline) {
            usleep(50_000);
        }

        $this->assertSame($expected, $openedSince);
    }

    private function identifiersOfOpenConnections(): array
    {
        $dsn = parse_url(getenv('REDIS_DSN') ?: 'redis://localhost:6379');
        parse_str($dsn['query'] ?? '', $options);
        $database = (int) ($options['database'] ?? 0);
        $redis = new Redis();
        $redis->connect($dsn['host'], $dsn['port'] ?? 6379);
        $redis->select($database);
        $ownIdentifier = (int) $redis->client('id');
        $identifiers = [];
        foreach ($redis->client('list') as $client) {
            if ((int) $client['db'] === $database && (int) $client['id'] !== $ownIdentifier) {
                $identifiers[] = (int) $client['id'];
            }
        }
        $redis->close();

        return $identifiers;
    }
}
