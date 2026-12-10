<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Scheduling\Duration;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DelayedHandlerOnCombinedDbalChannelsTest extends DbalMessagingTestCase
{
    public function test_a_delayed_handler_on_two_combined_database_channels_is_handled_once_after_the_delay(): void
    {
        $handler = new class () {
            /** @var string[] */
            public array $placed = [];

            #[Delayed(seconds: 10)]
            #[Asynchronous(['outbox', 'orders'])]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
                $this->placed[] = $orderId;
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), $handler],
            extensionObjects: [
                DbalBackedMessageChannelBuilder::create('outbox'),
                DbalBackedMessageChannelBuilder::create('orders'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
        );

        $ecotone->sendCommandWithRouting('place_order', 'order-1');
        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $handler->placed);

        $ecotone->advanceTimeBy(Duration::seconds(11));
        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame(['order-1'], $handler->placed);

        $ecotone->advanceTimeBy(Duration::seconds(11));
        $ecotone->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame(['order-1'], $handler->placed);
    }
}
