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

    private function bootstrap(object $handler): FlowTestSupport
    {
        $queueName = 'delivery_orders_stream_' . Uuid::v7()->toRfc4122();

        return $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [
                AmqpQueue::createStreamQueue($queueName),
                AmqpStreamChannelBuilder::create(channelName: 'delivery_orders_stream', startPosition: 'first', amqpConnectionReferenceName: AmqpLibConnection::class, queueName: $queueName),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
