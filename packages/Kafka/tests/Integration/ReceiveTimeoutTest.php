<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Gateway\MessagePublisher;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaConsumer;
use Ecotone\Api\Kafka\KafkaConsumerConfiguration;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Kafka\KafkaPublisherConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Kafka\ConnectionTestCase;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
#[RunTestsInSeparateProcesses]
final class ReceiveTimeoutTest extends TestCase
{
    private const SHORT_TIMEOUT_IN_MILLISECONDS = 500;
    private const DEFAULT_TIMEOUT_IN_MILLISECONDS = 10000;

    public function test_a_channel_waits_for_the_receive_timeout_of_its_consumer_configuration(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->ordersChannel('orders'),
            $this->consumerConfiguration('orders')->withReceiveTimeoutInMilliseconds(self::SHORT_TIMEOUT_IN_MILLISECONDS),
        ]);

        $this->assertWaited(self::SHORT_TIMEOUT_IN_MILLISECONDS, $this->millisecondsWaitedAfterTheLastOrder($ecotone));
    }

    public function test_a_channel_read_through_a_dynamic_channel_waits_for_the_receive_timeout_of_its_consumer_configuration(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->ordersChannel('orders_of_shop'),
            DynamicMessageChannelBuilder::createRoundRobin('orders', ['orders_of_shop']),
            $this->consumerConfiguration('orders_of_shop')->withReceiveTimeoutInMilliseconds(self::SHORT_TIMEOUT_IN_MILLISECONDS),
        ]);

        $this->assertWaited(self::SHORT_TIMEOUT_IN_MILLISECONDS, $this->millisecondsWaitedAfterTheLastOrder($ecotone));
    }

    public function test_a_zero_fixed_rate_does_not_override_the_dynamic_consumers_configured_wait(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->ordersChannel('orders_of_shop'),
            DynamicMessageChannelBuilder::createRoundRobin('orders', ['orders_of_shop']),
            PollingMetadata::create('orders')->withFixedRateInMilliseconds(0),
            $this->consumerConfiguration('orders_of_shop')->withReceiveTimeoutInMilliseconds(2500),
        ]);

        $this->assertWaited(2500, $this->millisecondsWaitedAfterTheLastOrder($ecotone));
    }

    public function test_the_execution_time_limit_caps_the_wait_after_assignment(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->ordersChannel('orders'),
            $this->consumerConfiguration('orders')->withReceiveTimeoutInMilliseconds(8000),
        ]);
        $ecotone->sendCommandWithRouting('order.place', 'milk');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withExecutionTimeLimitInMilliseconds(1500));

        $this->assertWaited(1500, $this->millisecondsSinceLastMessage($ecotone));
    }

    public function test_the_first_poll_of_an_idle_consumer_allows_ten_seconds_for_assignment(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->ordersChannel('orders'),
            $this->consumerConfiguration('orders')->withReceiveTimeoutInMilliseconds(self::SHORT_TIMEOUT_IN_MILLISECONDS),
        ]);
        $ecotone->sendCommandWithRouting('order.place', 'milk');
        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));

        $startedAt = hrtime(true);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertWaited(self::DEFAULT_TIMEOUT_IN_MILLISECONDS, (hrtime(true) - $startedAt) / 1e6);
    }

    public function test_the_receive_timeout_of_the_channel_wins_over_that_of_its_consumer_configuration_even_when_it_equals_the_default(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->ordersChannel('orders')->withReceiveTimeout(self::DEFAULT_TIMEOUT_IN_MILLISECONDS),
            $this->consumerConfiguration('orders')->withReceiveTimeoutInMilliseconds(self::SHORT_TIMEOUT_IN_MILLISECONDS),
        ]);

        $this->assertWaited(self::DEFAULT_TIMEOUT_IN_MILLISECONDS, $this->millisecondsWaitedAfterTheLastOrder($ecotone));
    }

    public function test_a_channel_without_a_receive_timeout_waits_for_the_default_one(): void
    {
        $ecotone = $this->bootstrapOrders([$this->ordersChannel('orders'), $this->consumerConfiguration('orders')]);

        $this->assertWaited(self::DEFAULT_TIMEOUT_IN_MILLISECONDS, $this->millisecondsWaitedAfterTheLastOrder($ecotone));
    }

    public function test_a_kafka_consumer_waits_for_the_receive_timeout_of_its_consumer_configuration(): void
    {
        $topicName = 'receive_timeout_' . Uuid::v7()->toRfc4122();
        $orders = new class () {
            private int $handledAt = 0;

            #[KafkaConsumer('orders_consumer', topics: "reference('ordersTopic').getTopics()")]
            public function place(string $order): void
            {
                $this->handledAt = hrtime(true);
            }

            #[QueryHandler('order.handledAt')]
            public function handledAt(): int
            {
                return $this->handledAt;
            }
        };
        $ordersTopic = new class ($topicName) {
            public function __construct(private string $topicName)
            {
            }

            public function getTopics(): array
            {
                return [$this->topicName];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$orders::class],
            [$orders, 'ordersTopic' => $ordersTopic, KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: [
                KafkaPublisherConfiguration::createWithDefaults($topicName),
                $this->consumerConfiguration('orders_consumer')->withReceiveTimeoutInMilliseconds(self::SHORT_TIMEOUT_IN_MILLISECONDS),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
        $ecotone->getGateway(MessagePublisher::class)->send('milk');

        $this->assertWaited(self::SHORT_TIMEOUT_IN_MILLISECONDS, $this->millisecondsWaitedAfterTheLastMessage($ecotone, 'orders_consumer'));
    }

    private function millisecondsWaitedAfterTheLastOrder(FlowTestSupport $ecotone): float
    {
        $ecotone->sendCommandWithRouting('order.place', 'milk');

        return $this->millisecondsWaitedAfterTheLastMessage($ecotone, 'orders');
    }

    private function millisecondsWaitedAfterTheLastMessage(FlowTestSupport $ecotone, string $consumerName): float
    {
        $ecotone->run($consumerName, ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        return $this->millisecondsSinceLastMessage($ecotone);
    }

    private function assertWaited(int $expectedMilliseconds, float $actualMilliseconds): void
    {
        $this->assertGreaterThanOrEqual($expectedMilliseconds - 50, $actualMilliseconds);
        $this->assertLessThan($expectedMilliseconds + 1500, $actualMilliseconds);
    }

    private function millisecondsSinceLastMessage(FlowTestSupport $ecotone): float
    {
        $finishedAt = hrtime(true);
        $handledAt = $ecotone->sendQueryWithRouting('order.handledAt');
        $this->assertGreaterThan(0, $handledAt);

        return ($finishedAt - $handledAt) / 1e6;
    }

    private function ordersChannel(string $channelName): KafkaMessageChannelBuilder
    {
        $topic = 'receive_timeout_' . Uuid::v7()->toRfc4122();

        return KafkaMessageChannelBuilder::create(channelName: $channelName, topicName: $topic, messageGroupId: $topic);
    }

    private function consumerConfiguration(string $endpointId): KafkaConsumerConfiguration
    {
        return KafkaConsumerConfiguration::createWithDefaults($endpointId)->setConfiguration('enable.partition.eof', 'false');
    }

    private function bootstrapOrders(array $extensionObjects): FlowTestSupport
    {
        $orders = new class () {
            private int $handledAt = 0;

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->handledAt = hrtime(true);
            }

            #[QueryHandler('order.handledAt')]
            public function handledAt(): int
            {
                return $this->handledAt;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [$orders::class],
            [$orders, KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: $extensionObjects,
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
        );
    }
}
