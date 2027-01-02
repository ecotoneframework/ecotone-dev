<?php

declare(strict_types=1);

namespace Test\Ecotone\Sqs\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Sqs\SqsBackedMessageChannelBuilder;
use Ecotone\Api\Sqs\SqsConnectionFactory;
use Test\Ecotone\Sqs\ConnectionTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesRefusedBySqsTest extends ConnectionTestCase
{
    public function test_a_handler_with_time_to_live_on_an_sqs_channel_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[TimeToLive(1000)]
            #[Asynchronous('delivery_orders')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };

        $this->expectExceptionCode(11044);
        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[TimeToLive], but message channel `delivery_orders` does not expire messages, so the message would stay in the channel until it is handled. Remove #[TimeToLive] from this handler, or send it through a message channel that expires messages.');

        $this->bootstrap($handler, 'delivery_orders');
    }

    public function test_a_handler_delayed_for_longer_than_sqs_allows_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[Delayed(minutes: 20)]
            #[Asynchronous('delivery_orders')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[Delayed] of 1200 seconds, but message channel `delivery_orders` delays a message for at most 900 seconds. Lower the delay to 900 seconds or less, or send it through a message channel without that limit.');

        $this->bootstrap($handler, 'delivery_orders');
    }

    public function test_a_delayed_handler_on_an_sqs_fifo_channel_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[Delayed(seconds: 1)]
            #[Asynchronous('delivery_orders.fifo')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[Delayed], but message channel `delivery_orders.fifo` does not delay messages, so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or send it through a message channel that delays messages.');

        $this->bootstrap($handler, 'delivery_orders.fifo');
    }

    public function test_a_handler_delayed_within_what_sqs_allows_is_accepted(): void
    {
        $handler = new class () {
            #[Delayed(minutes: 15)]
            #[Asynchronous('delivery_orders')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }

            #[QueryHandler('is_running')]
            public function isRunning(): bool
            {
                return true;
            }
        };

        self::assertTrue($this->bootstrap($handler, 'delivery_orders')->sendQueryWithRouting('is_running'));
    }

    private function bootstrap(object $handler, string $channel): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, SqsConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [SqsBackedMessageChannelBuilder::create($channel)],
            enabledModules: [ModulePackageList::SQS_PACKAGE],
        );
    }
}
