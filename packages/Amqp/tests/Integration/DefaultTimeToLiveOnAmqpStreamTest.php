<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpStreamChannelBuilder;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ErrorCode\HandlerAttributeErrorCode;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use Exception;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DefaultTimeToLiveOnAmqpStreamTest extends AmqpMessagingTestCase
{
    public function test_a_positive_default_time_to_live_on_a_stream_channel_is_refused_at_bootstrap(): void
    {
        $this->expectRefusalOf('orders');

        $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(1000));
    }

    public function test_a_negative_default_time_to_live_on_a_stream_channel_is_refused_at_bootstrap(): void
    {
        $this->expectRefusalOf('orders');

        $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(-1));
    }

    public function test_a_default_time_to_live_on_a_stream_channel_inside_a_dynamic_channel_is_refused_at_bootstrap(): void
    {
        $this->expectRefusalOf('orders_of_one_region');

        $this->bootstrap($this->channelByRegion());
    }

    public function test_a_positive_default_time_to_live_on_a_stream_channel_is_refused_at_bootstrap_without_the_amqp_module(): void
    {
        $this->expectRefusalOf('orders');

        $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(1000), []);
    }

    public function test_a_negative_default_time_to_live_on_a_stream_channel_is_refused_at_bootstrap_without_the_amqp_module(): void
    {
        $this->expectRefusalOf('orders');

        $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(-1), []);
    }

    public function test_a_default_time_to_live_on_a_stream_channel_inside_a_dynamic_channel_is_refused_at_bootstrap_without_the_amqp_module(): void
    {
        $this->expectRefusalOf('orders_of_one_region');

        $this->bootstrap($this->channelByRegion(), []);
    }

    public function test_a_default_time_to_live_of_zero_on_a_stream_channel_is_accepted(): void
    {
        if (getenv('AMQP_IMPLEMENTATION') !== 'lib') {
            $this->markTestSkipped('Stream tests require AMQP lib');
        }
        $ecotone = $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(0));

        $ecotone->sendCommandWithRouting('order.place', 'order-1');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 10000));

        self::assertSame(['order-1'], $ecotone->sendQueryWithRouting('order.placed'));
    }

    public function test_a_default_time_to_live_on_a_queue_channel_is_accepted(): void
    {
        $ecotone = $this->bootstrap(
            AmqpBackedMessageChannelBuilder::create(channelName: 'orders', queueName: 'orders_' . Uuid::v7()->toRfc4122())->withDefaultTimeToLive(60000),
        );

        $ecotone->sendCommandWithRouting('order.place', 'order-1');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 3000));

        self::assertSame(['order-1'], $ecotone->sendQueryWithRouting('order.placed'));
    }

    private function expectRefusalOf(string $channelName): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionCode(HandlerAttributeErrorCode::TimeToLiveOnChannelThatDoesNotExpire->value);
        $this->expectExceptionMessage("Message channel `{$channelName}` has a default time to live, set with withDefaultTimeToLive(), but it does not expire messages, so a message would stay in the channel until it is handled. Remove withDefaultTimeToLive() from the channel, or use a message channel that expires messages. To have old messages dropped anyway, limit at the broker how long it keeps them.");
    }

    private function orders(): object
    {
        return new class () {
            private array $placed = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'place_order')]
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
    }

    private function channelByRegion(): DynamicMessageChannelBuilder
    {
        return DynamicMessageChannelBuilder::createRoundRobin('orders', ['orders_of_one_region'])
            ->withInternalChannels([$this->channel('orders_of_one_region')->withDefaultTimeToLive(1000)]);
    }

    private function channel(string $channelName): AmqpStreamChannelBuilder
    {
        return AmqpStreamChannelBuilder::create(channelName: $channelName, queueName: $channelName . '_' . Uuid::v7()->toRfc4122());
    }

    private function bootstrap(MessageChannelBuilder $channel, array $enabledModules = [ModulePackageList::AMQP_PACKAGE]): FlowTestSupport
    {
        $orders = $this->orders();

        return $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [$channel],
            enabledModules: $enabledModules,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
