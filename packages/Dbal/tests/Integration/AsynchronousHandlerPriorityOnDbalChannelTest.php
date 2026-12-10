<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Priority;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\OutboxForwardingMessageChannel;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class AsynchronousHandlerPriorityOnDbalChannelTest extends DbalMessagingTestCase
{
    public function test_a_message_of_a_handler_with_higher_priority_is_handled_before_the_ones_waiting(): void
    {
        $ecotone = $this->bootstrapOrders();

        $ecotone->sendCommandWithRouting('order.standard', 'espresso');
        $ecotone->sendCommandWithRouting('order.urgent', 'flat white');
        $ecotone->sendCommandWithRouting('order.standard', 'latte');
        $ecotone->sendCommandWithRouting('order.urgent', 'cortado');

        $this->assertSame(
            ['flat white', 'cortado', 'espresso', 'latte'],
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages())->sendQueryWithRouting('order.handled'),
        );
    }

    public function test_a_message_of_a_handler_with_lower_priority_is_handled_after_the_ones_without_any(): void
    {
        $ecotone = $this->bootstrapOrders();

        $ecotone->sendCommandWithRouting('order.whenever', 'decaf');
        $ecotone->sendCommandWithRouting('order.standard', 'espresso');
        $ecotone->sendCommandWithRouting('order.explicitDefault', 'mocha');
        $ecotone->sendCommandWithRouting('order.standard', 'latte');

        $this->assertSame(
            ['espresso', 'mocha', 'latte', 'decaf'],
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages())->sendQueryWithRouting('order.handled'),
        );
    }

    public function test_priority_sent_in_metadata_decides_the_order(): void
    {
        $ecotone = $this->bootstrapOrders();

        $ecotone->sendCommandWithRouting('order.standard', 'espresso');
        $ecotone->sendCommandWithRouting('order.standard', 'latte', metadata: [MessageHeaders::PRIORITY => 10]);
        $ecotone->sendCommandWithRouting('order.urgent', 'flat white');

        $this->assertSame(
            ['latte', 'flat white', 'espresso'],
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages())->sendQueryWithRouting('order.handled'),
        );
    }

    public function test_the_handler_receives_the_priority_its_message_was_sent_with(): void
    {
        $ecotone = $this->bootstrapOrders();

        $ecotone->sendCommandWithRouting('order.urgent', 'flat white');
        $ecotone->sendCommandWithRouting('order.whenever', 'decaf');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([5, -1], $ecotone->sendQueryWithRouting('order.handledPriorities'));
    }

    public function test_the_subscriber_of_an_event_with_higher_priority_handles_it_before_the_ones_waiting(): void
    {
        $subscribers = new class () {
            private array $handled = [];

            #[Asynchronous('orders')]
            #[EventHandler('order.placed', endpointId: 'order.notifying')]
            public function notify(string $order): void
            {
                $this->handled[] = "notify {$order}";
            }

            #[Priority(5)]
            #[Asynchronous('orders')]
            #[EventHandler('order.placed', endpointId: 'order.reserving')]
            public function reserve(string $order): void
            {
                $this->handled[] = "reserve {$order}";
            }

            #[QueryHandler('order.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$subscribers::class],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), $subscribers],
            extensionObjects: [DbalBackedMessageChannelBuilder::create('orders')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );

        $ecotone->publishEventWithRouting('order.placed', 'A');
        $ecotone->publishEventWithRouting('order.placed', 'B');

        $this->assertSame(
            ['reserve A', 'reserve B', 'notify A', 'notify B'],
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages())->sendQueryWithRouting('order.handled'),
        );
    }

    public function test_the_first_of_combined_channels_hands_over_the_message_with_higher_priority_first(): void
    {
        $handler = new class () {
            private array $handled = [];

            #[Asynchronous(['outbox', 'orders'])]
            #[CommandHandler('order.standard', endpointId: 'order.standard.endpoint')]
            public function standard(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority(5)]
            #[Asynchronous(['outbox', 'orders'])]
            #[CommandHandler('order.urgent', endpointId: 'order.urgent.endpoint')]
            public function urgent(string $order): void
            {
                $this->handled[] = $order;
            }

            #[QueryHandler('order.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), $handler],
            extensionObjects: [
                DbalBackedMessageChannelBuilder::create('outbox'),
                SimpleMessageChannelBuilder::createQueueChannel('orders', delayable: false),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );

        $ecotone->sendCommandWithRouting('order.standard', 'espresso');
        $ecotone->sendCommandWithRouting('order.urgent', 'flat white');

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame(['flat white'], $ecotone->sendQueryWithRouting('order.handled'));

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame(['flat white', 'espresso'], $ecotone->sendQueryWithRouting('order.handled'));
    }

    public function test_an_outbox_forwards_the_message_with_higher_priority_first(): void
    {
        $handler = new class () {
            private array $handled = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.standard', endpointId: 'order.standard.endpoint')]
            public function standard(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority(5)]
            #[Asynchronous('orders')]
            #[CommandHandler('order.urgent', endpointId: 'order.urgent.endpoint')]
            public function urgent(string $order): void
            {
                $this->handled[] = $order;
            }

            #[QueryHandler('order.handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), $handler],
            extensionObjects: [
                OutboxForwardingMessageChannel::create('orders', 'outbox', 'processing')->withMaxForwardingBatchSize(1),
                DbalBackedMessageChannelBuilder::create('outbox'),
                SimpleMessageChannelBuilder::createQueueChannel('processing', delayable: false),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('order.standard', 'espresso');
        $ecotone->sendCommandWithRouting('order.urgent', 'flat white');

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotone->run('processing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame(['flat white'], $ecotone->sendQueryWithRouting('order.handled'));

        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('processing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame(['flat white', 'espresso'], $ecotone->sendQueryWithRouting('order.handled'));
    }

    private function bootstrapOrders(): FlowTestSupport
    {
        $handler = new class () {
            private array $handled = [];
            private array $priorities = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.standard', endpointId: 'order.standard.endpoint')]
            public function standard(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority]
            #[Asynchronous('orders')]
            #[CommandHandler('order.explicitDefault', endpointId: 'order.explicitDefault.endpoint')]
            public function explicitDefault(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority(5)]
            #[Asynchronous('orders')]
            #[CommandHandler('order.urgent', endpointId: 'order.urgent.endpoint')]
            public function urgent(string $order, #[Header(MessageHeaders::PRIORITY)] int $priority): void
            {
                $this->handled[] = $order;
                $this->priorities[] = $priority;
            }

            #[Priority(-1)]
            #[Asynchronous('orders')]
            #[CommandHandler('order.whenever', endpointId: 'order.whenever.endpoint')]
            public function whenever(string $order, #[Header(MessageHeaders::PRIORITY)] int $priority): void
            {
                $this->handled[] = $order;
                $this->priorities[] = $priority;
            }

            #[QueryHandler('order.handled')]
            public function handled(): array
            {
                return $this->handled;
            }

            #[QueryHandler('order.handledPriorities')]
            public function handledPriorities(): array
            {
                return $this->priorities;
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), $handler],
            extensionObjects: [DbalBackedMessageChannelBuilder::create('orders')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );
    }
}
