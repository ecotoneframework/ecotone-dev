<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Consumer;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Messaging\Consumer\ConsumerPositionTracker;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class FlowTestingConsumerPositionsTest extends DbalMessagingTestCase
{
    public function test_flow_test_given_the_connection_tracks_stream_positions_in_memory(): void
    {
        $stream = SimpleMessageChannelBuilder::createStreamingChannel('orders');
        $connection = [DbalConnectionFactory::class => $this->getConnectionFactory()];

        $first = $this->application($stream, $connection);
        $first->sendCommandWithRouting('order.place', 'milk');
        $first->sendCommandWithRouting('order.place', 'bread');
        $first->run('orders');

        $second = $this->application($stream, $connection);
        $second->run('orders');

        $this->assertSame(['milk', 'bread'], $first->sendQueryWithRouting('order.placed'));
        $this->assertSame(['milk', 'bread'], $second->sendQueryWithRouting('order.placed'));
    }

    public function test_flow_test_given_the_connection_uses_the_position_tracker_the_application_provides(): void
    {
        $stream = SimpleMessageChannelBuilder::createStreamingChannel('orders');
        $services = [DbalConnectionFactory::class => $this->getConnectionFactory(), ConsumerPositionTracker::class => $this->positionTracker()];

        $first = $this->application($stream, $services);
        $first->sendCommandWithRouting('order.place', 'milk');
        $first->sendCommandWithRouting('order.place', 'bread');
        $first->run('orders');

        $second = $this->application($stream, $services);
        $second->run('orders');

        $this->assertSame(['milk', 'bread'], $first->sendQueryWithRouting('order.placed'));
        $this->assertSame([], $second->sendQueryWithRouting('order.placed'));
    }

    private function positionTracker(): ConsumerPositionTracker
    {
        return new class () implements ConsumerPositionTracker {
            private array $positions = [];

            public function loadPosition(string $consumerId): ?string
            {
                return $this->positions[$consumerId] ?? null;
            }

            public function savePosition(string $consumerId, string $position): void
            {
                $this->positions[$consumerId] = $position;
            }

            public function deletePosition(string $consumerId): void
            {
                unset($this->positions[$consumerId]);
            }
        };
    }

    private function application(SimpleMessageChannelBuilder $stream, array $services): FlowTestSupport
    {
        $orders = new class () {
            private array $placed = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'placeOrder')]
            public function place(string $product): void
            {
                $this->placed[] = $product;
            }

            #[QueryHandler('order.placed')]
            public function placed(): array
            {
                return $this->placed;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [$orders::class],
            [$orders, ...$services],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            extensionObjects: [$stream, DbalConfiguration::createWithDefaults()->withDeduplication(false)],
        );
    }
}
