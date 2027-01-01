<?php

declare(strict_types=1);

namespace Test\Ecotone\Sqs\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ErrorCode\HandlerAttributeErrorCode;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Sqs\SqsBackedMessageChannelBuilder;
use Ecotone\Api\Sqs\SqsConnectionFactory;
use Ecotone\Test\LicenceTesting;
use Exception;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Sqs\ConnectionTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class DefaultTimeToLiveOnSqsTest extends ConnectionTestCase
{
    public function test_a_positive_default_time_to_live_on_an_sqs_channel_is_refused_at_bootstrap(): void
    {
        $this->expectRefusalOf('orders');

        $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(1000));
    }

    public function test_a_negative_default_time_to_live_on_an_sqs_channel_is_refused_at_bootstrap(): void
    {
        $this->expectRefusalOf('orders');

        $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(-1));
    }

    public function test_a_default_time_to_live_on_an_sqs_channel_inside_a_dynamic_channel_is_refused_at_bootstrap(): void
    {
        $this->expectRefusalOf('orders_of_one_region');

        $this->bootstrap($this->channelByRegion());
    }

    public function test_a_positive_default_time_to_live_on_an_sqs_channel_is_refused_at_bootstrap_without_the_sqs_module(): void
    {
        $this->expectRefusalOf('orders');

        $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(1000), []);
    }

    public function test_a_negative_default_time_to_live_on_an_sqs_channel_is_refused_at_bootstrap_without_the_sqs_module(): void
    {
        $this->expectRefusalOf('orders');

        $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(-1), []);
    }

    public function test_a_default_time_to_live_on_an_sqs_channel_inside_a_dynamic_channel_is_refused_at_bootstrap_without_the_sqs_module(): void
    {
        $this->expectRefusalOf('orders_of_one_region');

        $this->bootstrap($this->channelByRegion(), []);
    }

    public function test_a_default_time_to_live_of_zero_on_an_sqs_channel_is_accepted(): void
    {
        $orderId = Uuid::v7()->toRfc4122();
        $ecotone = $this->bootstrap($this->channel('orders')->withDefaultTimeToLive(0));

        $ecotone->sendCommandWithRouting('order.place', $orderId);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));

        self::assertContains($orderId, $ecotone->sendQueryWithRouting('order.placed'));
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

    private function channel(string $channelName): SqsBackedMessageChannelBuilder
    {
        return SqsBackedMessageChannelBuilder::create($channelName);
    }

    private function bootstrap(MessageChannelBuilder $channel, array $enabledModules = [ModulePackageList::SQS_PACKAGE]): FlowTestSupport
    {
        $orders = $this->orders();

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, SqsConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [$channel],
            enabledModules: $enabledModules,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
