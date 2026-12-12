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
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\InMemoryDocumentStore;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class FlowTestingConsumerPositionsTest extends DbalMessagingTestCase
{
    public function test_flow_test_given_the_connection_resumes_a_stream_where_another_application_stopped(): void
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
        $this->assertSame([], $second->sendQueryWithRouting('order.placed'));
    }

    public function test_flow_test_without_the_connection_reads_a_stream_from_its_beginning(): void
    {
        $stream = SimpleMessageChannelBuilder::createStreamingChannel('orders');

        $first = $this->application($stream, []);
        $first->sendCommandWithRouting('order.place', 'milk');
        $first->sendCommandWithRouting('order.place', 'bread');
        $first->run('orders');

        $second = $this->application($stream, []);
        $second->run('orders');

        $this->assertSame(['milk', 'bread'], $first->sendQueryWithRouting('order.placed'));
        $this->assertSame(['milk', 'bread'], $second->sendQueryWithRouting('order.placed'));
    }

    public function test_flow_test_keeps_positions_in_the_document_store_the_application_provides(): void
    {
        $stream = SimpleMessageChannelBuilder::createStreamingChannel('orders');
        $services = [DbalConnectionFactory::class => $this->getConnectionFactory(), DocumentStore::class => InMemoryDocumentStore::createEmpty()];

        $first = $this->application($stream, $services);
        $first->sendCommandWithRouting('order.place', 'milk');
        $first->run('orders');

        $second = $this->application($stream, $services);
        $second->run('orders');

        $third = $this->application($stream, [DbalConnectionFactory::class => $this->getConnectionFactory()]);
        $third->run('orders');

        $this->assertSame([], $second->sendQueryWithRouting('order.placed'));
        $this->assertSame(['milk'], $third->sendQueryWithRouting('order.placed'));
    }

    public function test_flow_test_with_the_document_store_disabled_keeps_positions_in_memory(): void
    {
        $stream = SimpleMessageChannelBuilder::createStreamingChannel('orders');
        $connection = [DbalConnectionFactory::class => $this->getConnectionFactory()];
        $withoutDocumentStore = DbalConfiguration::createWithDefaults()->withDocumentStore(false);

        $first = $this->application($stream, $connection, $withoutDocumentStore);
        $first->sendCommandWithRouting('order.place', 'milk');
        $first->run('orders');

        $second = $this->application($stream, $connection, $withoutDocumentStore);
        $second->run('orders');

        $this->assertSame(['milk'], $first->sendQueryWithRouting('order.placed'));
        $this->assertSame(['milk'], $second->sendQueryWithRouting('order.placed'));
    }

    public function test_flow_test_with_position_tracking_disabled_keeps_positions_in_memory(): void
    {
        $stream = SimpleMessageChannelBuilder::createStreamingChannel('orders');
        $connection = [DbalConnectionFactory::class => $this->getConnectionFactory()];
        $withoutTracking = DbalConfiguration::createWithDefaults()->withConsumerPositionTracking(false);

        $first = $this->application($stream, $connection, $withoutTracking);
        $first->sendCommandWithRouting('order.place', 'milk');
        $first->run('orders');

        $second = $this->application($stream, $connection, $withoutTracking);
        $second->run('orders');

        $this->assertSame(['milk'], $second->sendQueryWithRouting('order.placed'));
    }

    private function application(SimpleMessageChannelBuilder $stream, array $services, ?DbalConfiguration $dbalConfiguration = null): FlowTestSupport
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
            extensionObjects: [$stream, ($dbalConfiguration ?? DbalConfiguration::createWithDefaults())->withDeduplication(false)],
        );
    }
}
