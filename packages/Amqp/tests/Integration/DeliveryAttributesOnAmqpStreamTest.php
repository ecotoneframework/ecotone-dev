<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpLibConnectionFactory as AmqpLibConnection;
use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Amqp\AmqpStreamChannelBuilder;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesRefusedByAmqpStreamTest extends AmqpMessagingTestCase
{
    public function test_a_handler_with_time_to_live_on_a_stream_channel_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[TimeToLive(1000)]
            #[Asynchronous('delivery_orders_stream')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[TimeToLive], but message channel `delivery_orders_stream` does not expire messages, so the message would stay in the channel until it is handled. Remove #[TimeToLive] from this handler, or send it through a message channel that expires messages.');

        $this->bootstrap($handler);
    }

    public function test_a_delayed_handler_on_a_stream_channel_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[Delayed(seconds: 1)]
            #[Asynchronous('delivery_orders_stream')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[Delayed], but message channel `delivery_orders_stream` does not delay messages, so the message would be handled as soon as it is sent. Remove #[Delayed] from this handler, or send it through a message channel that delays messages.');

        $this->bootstrap($handler);
    }

    private function bootstrap(object $handler): void
    {
        $this->bootstrapFlowTesting(
            [$handler::class],
            [$handler, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [
                AmqpQueue::createStreamQueue('delivery_orders_stream'),
                AmqpStreamChannelBuilder::create(channelName: 'delivery_orders_stream', startPosition: 'first', amqpConnectionReferenceName: AmqpLibConnection::class, queueName: 'delivery_orders_stream'),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
