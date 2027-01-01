<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class BatchOverDynamicChannelTest extends DbalMessagingTestCase
{
    public static function commands(): iterable
    {
        yield 'a batch' => [BatchMessage::constructEmpty()->append('milk')->append('bread', ['customer' => 'bob']), [['milk', 'ann'], ['bread', 'bob']]];
        yield 'a single message' => ['milk', [['milk', 'ann']]];
    }

    #[DataProvider('commands')]
    public function test_every_message_over_a_database_channel_inside_a_dynamic_one_reaches_its_handler_with_its_headers(BatchMessage|string $command, array $expected): void
    {
        $orders = new class () {
            public array $handled = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order_place')]
            public function place(string $order, #[Header('customer')] string $customer): void
            {
                $this->handled[] = [$order, $customer];
            }
        };
        $service = $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, DbalConnectionFactory::class => $this->connectionForTenantA()],
            extensionObjects: [
                DynamicMessageChannelBuilder::createRoundRobin('orders', ['stored_orders'])->withInternalChannels([DbalBackedMessageChannelBuilder::create('stored_orders')->withHighThroughputPublishing()]),
                DbalBackedMessageChannelBuilder::create('channel_that_sets_up_the_table'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $service->runConsoleCommand('ecotone:migration:database:setup', ['initialize' => true]);

        $service->sendCommandWithRouting(routingKey: 'order.place', command: $command, metadata: ['customer' => 'ann']);
        $service->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame($expected, $orders->handled);
    }
}
