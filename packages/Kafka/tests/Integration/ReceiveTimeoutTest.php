<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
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

        $this->assertLessThan(self::DEFAULT_TIMEOUT_IN_MILLISECONDS / 2, $this->millisecondsWaitedAfterTheLastOrder($ecotone));
    }

    public function test_a_channel_read_through_a_dynamic_channel_waits_for_the_receive_timeout_of_its_consumer_configuration(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->ordersChannel('orders_of_shop'),
            DynamicMessageChannelBuilder::createRoundRobin('orders', ['orders_of_shop']),
            $this->consumerConfiguration('orders_of_shop')->withReceiveTimeoutInMilliseconds(self::SHORT_TIMEOUT_IN_MILLISECONDS),
        ]);

        $this->assertLessThan(self::DEFAULT_TIMEOUT_IN_MILLISECONDS / 2, $this->millisecondsWaitedAfterTheLastOrder($ecotone));
    }

    public function test_the_receive_timeout_of_the_channel_wins_over_that_of_its_consumer_configuration_even_when_it_equals_the_default(): void
    {
        $ecotone = $this->bootstrapOrders([
            $this->ordersChannel('orders')->withReceiveTimeout(self::DEFAULT_TIMEOUT_IN_MILLISECONDS),
            $this->consumerConfiguration('orders')->withReceiveTimeoutInMilliseconds(self::SHORT_TIMEOUT_IN_MILLISECONDS),
        ]);

        $this->assertGreaterThan(self::DEFAULT_TIMEOUT_IN_MILLISECONDS * 0.9, $this->millisecondsWaitedAfterTheLastOrder($ecotone));
    }

    public function test_a_channel_without_a_receive_timeout_waits_for_the_default_one(): void
    {
        $ecotone = $this->bootstrapOrders([$this->ordersChannel('orders'), $this->consumerConfiguration('orders')]);

        $this->assertGreaterThan(self::DEFAULT_TIMEOUT_IN_MILLISECONDS * 0.9, $this->millisecondsWaitedAfterTheLastOrder($ecotone));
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
        );
        $ecotone->getGateway(MessagePublisher::class)->send('milk');

        $this->assertLessThan(self::DEFAULT_TIMEOUT_IN_MILLISECONDS / 2, $this->millisecondsWaitedAfterTheLastMessage($ecotone, 'orders_consumer'));
    }

    private function millisecondsWaitedAfterTheLastOrder(FlowTestSupport $ecotone): float
    {
        $ecotone->sendCommandWithRouting('order.place', 'milk');

        return $this->millisecondsWaitedAfterTheLastMessage($ecotone, 'orders');
    }

    private function millisecondsWaitedAfterTheLastMessage(FlowTestSupport $ecotone, string $consumerName): float
    {
        $ecotone->run($consumerName, ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $finishedAt = hrtime(true);
        $handledAt = $ecotone->sendQueryWithRouting('order.handledAt');
        $this->assertGreaterThan(0, $handledAt);

        return ($finishedAt - $handledAt) / 1e6;
    }

    private function ordersChannel(string $channelName): KafkaMessageChannelBuilder
    {
        return KafkaMessageChannelBuilder::create($channelName, topicName: 'receive_timeout_' . Uuid::v7()->toRfc4122());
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
        );
    }
}
