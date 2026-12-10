<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpLibConnectionFactory as AmqpLibConnection;
use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Amqp\AmqpStreamChannelBuilder;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\LicenceTesting;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeliveryAttributesOnAmqpStreamTest extends AmqpMessagingTestCase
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

    public function test_a_delayed_handler_on_a_stream_channel_is_handled_after_its_delay(): void
    {
        if (getenv('AMQP_IMPLEMENTATION') !== 'lib') {
            $this->markTestSkipped('Stream tests require AMQP lib');
        }
        $handler = new class () {
            /** @var string[] */
            public array $placed = [];

            #[Delayed(seconds: 2)]
            #[Asynchronous('delivery_orders_stream')]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
                $this->placed[] = $orderId;
            }
        };
        $ecotone = $this->bootstrap($handler);

        $ecotone->sendCommandWithRouting('place_order', 'order-1');
        $ecotone->run('delivery_orders_stream', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $handler->placed);

        $ecotone->run('delivery_orders_stream', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 10000));
        self::assertSame(['order-1'], $handler->placed);
    }

    public function test_a_handler_with_time_to_live_on_combined_channels_whose_first_channel_is_a_stream_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[TimeToLive(500)]
            #[Asynchronous(['delivery_orders_stream', 'delivery_orders_queue'])]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Handler ' . $handler::class . '::place (endpoint `place_order_handler`) has #[TimeToLive], but message channel `delivery_orders_stream` does not expire messages, and it is the first of the combined message channels `delivery_orders_stream`, `delivery_orders_queue`, the only one a message is expired in, so the message would stay in the channel until it is handled. Remove #[TimeToLive] from this handler, or put a message channel that expires messages first.');

        $this->bootstrap($handler);
    }

    public function test_a_handler_with_time_to_live_on_combined_channels_is_handled_when_forwarded_from_the_first_channel_in_time(): void
    {
        if (getenv('AMQP_IMPLEMENTATION') !== 'lib') {
            $this->markTestSkipped('Stream tests require AMQP lib');
        }
        $handler = $this->handlerWithTimeToLiveOnAQueueThenAStream();
        $ecotone = $this->bootstrap($handler);

        $ecotone->sendCommandWithRouting('place_order', 'order-1');
        $ecotone->run('delivery_orders_queue', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 3000));
        $ecotone->run('delivery_orders_stream', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 10000));

        self::assertSame(['order-1'], $handler->placed);
    }

    public function test_a_handler_with_time_to_live_on_combined_channels_is_not_handled_when_the_message_expired_in_the_first_channel(): void
    {
        if (getenv('AMQP_IMPLEMENTATION') !== 'lib') {
            $this->markTestSkipped('Stream tests require AMQP lib');
        }
        $handler = $this->handlerWithTimeToLiveOnAQueueThenAStream();
        $ecotone = $this->bootstrap($handler);

        $ecotone->sendCommandWithRouting('place_order', 'order-1');
        $ecotone->run('delivery_orders_stream', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1500));
        $ecotone->run('delivery_orders_queue', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $ecotone->run('delivery_orders_stream', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame([], $handler->placed);
    }

    private function handlerWithTimeToLiveOnAQueueThenAStream(): object
    {
        return new class () {
            /** @var string[] */
            public array $placed = [];

            #[TimeToLive(500)]
            #[Asynchronous(['delivery_orders_queue', 'delivery_orders_stream'])]
            #[CommandHandler('place_order', endpointId: 'place_order_handler')]
            public function place(string $orderId): void
            {
                $this->placed[] = $orderId;
            }
        };
    }

    private function bootstrap(object $handler): FlowTestSupport
    {
        $queueName = 'delivery_orders_stream_' . Uuid::v7()->toRfc4122();

        return $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [
                AmqpQueue::createStreamQueue($queueName),
                AmqpStreamChannelBuilder::create(channelName: 'delivery_orders_stream', startPosition: 'first', amqpConnectionReferenceName: AmqpLibConnection::class, queueName: $queueName),
                AmqpBackedMessageChannelBuilder::create(channelName: 'delivery_orders_queue', queueName: 'delivery_orders_queue_' . Uuid::v7()->toRfc4122()),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
