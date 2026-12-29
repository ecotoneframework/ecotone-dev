<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\MessagePublisher;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaConsumer;
use Ecotone\Api\Kafka\KafkaConsumerConfiguration;
use Ecotone\Api\Kafka\KafkaHeader;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Kafka\KafkaPublisherConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Test\Ecotone\Kafka\ConnectionTestCase;
use Test\Ecotone\Kafka\KafkaTopicWithPartitions;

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
final class ConsumerOfATopicWithManyPartitionsTest extends TestCase
{
    private const STARTED_AT = '2026-01-01 12:00:00 UTC';
    private const LONGER_THAN_ANY_TEST_RUN_IN_MILLISECONDS = 60000;

    public function test_consumer_handles_the_messages_waiting_on_many_partitions_without_waiting_between_them(): void
    {
        $ecotone = $this->bootstrapOrders(KafkaTopicWithPartitions::create('many_partitions', partitions: 64));
        $this->placeOrders($ecotone, 10);

        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 10, executionTimeLimitInMilliseconds: 1000));

        $this->assertSame($this->orders(10), $ecotone->sendQueryWithRouting('orders.placed'));
    }

    public function test_consumer_finishing_when_no_messages_are_left_handles_every_message_waiting_on_many_partitions(): void
    {
        $ecotone = $this->bootstrapOrders(KafkaTopicWithPartitions::create('many_partitions', partitions: 64));
        $this->placeOrders($ecotone, 20);

        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame($this->orders(20), $ecotone->sendQueryWithRouting('orders.placed'));
    }

    public function test_consumer_finishing_when_no_messages_are_left_finishes_before_its_receive_timeout_once_every_partition_is_read(): void
    {
        $ecotone = $this->bootstrapOrders(KafkaTopicWithPartitions::create('many_partitions', partitions: 64), receiveTimeoutInMilliseconds: self::LONGER_THAN_ANY_TEST_RUN_IN_MILLISECONDS);
        $this->placeOrders($ecotone, 5);

        $startedAt = hrtime(true);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertLessThan(self::LONGER_THAN_ANY_TEST_RUN_IN_MILLISECONDS / 2, (hrtime(true) - $startedAt) / 1e6);
        $this->assertSame($this->orders(5), $ecotone->sendQueryWithRouting('orders.placed'));
    }

    public function test_consumer_finishing_when_no_messages_are_left_finishes_before_its_receive_timeout_on_a_topic_with_one_partition(): void
    {
        $ecotone = $this->bootstrapOrders(KafkaTopicWithPartitions::create('one_partition', partitions: 1), receiveTimeoutInMilliseconds: self::LONGER_THAN_ANY_TEST_RUN_IN_MILLISECONDS);
        $this->placeOrders($ecotone, 5);

        $startedAt = hrtime(true);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertLessThan(self::LONGER_THAN_ANY_TEST_RUN_IN_MILLISECONDS / 2, (hrtime(true) - $startedAt) / 1e6);
        $this->assertSame($this->orders(5), $ecotone->sendQueryWithRouting('orders.placed'));
    }

    public function test_consumer_finishing_when_no_messages_are_left_finishes_before_its_receive_timeout_when_every_partition_is_empty(): void
    {
        $ecotone = $this->bootstrapOrders(KafkaTopicWithPartitions::create('many_partitions', partitions: 64), receiveTimeoutInMilliseconds: self::LONGER_THAN_ANY_TEST_RUN_IN_MILLISECONDS);

        $startedAt = hrtime(true);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertLessThan(self::LONGER_THAN_ANY_TEST_RUN_IN_MILLISECONDS / 2, (hrtime(true) - $startedAt) / 1e6);
        $this->assertSame([], $ecotone->sendQueryWithRouting('orders.placed'));
    }

    public function test_consumer_finishing_when_no_messages_are_left_handles_the_messages_placed_after_its_previous_run_read_every_partition(): void
    {
        $ecotone = $this->bootstrapOrders(KafkaTopicWithPartitions::create('many_partitions', partitions: 64));
        $this->placeOrders($ecotone, 5);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->placeOrders($ecotone, orders: 20, firstOrder: 6);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame($this->orders(25), $ecotone->sendQueryWithRouting('orders.placed'));
    }

    public function test_idle_consumer_whose_every_partition_is_read_reaches_its_execution_time_limit_on_the_waits_between_its_receives(): void
    {
        $ecotone = $this->bootstrapOrders(KafkaTopicWithPartitions::create('many_partitions', partitions: 64));
        $this->placeOrders($ecotone, 5);

        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1000, executionTimeLimitInMilliseconds: 3000));

        $this->assertSame($this->orders(5), $ecotone->sendQueryWithRouting('orders.placed'));
    }

    public function test_kafka_consumer_finishing_when_no_messages_are_left_handles_every_message_waiting_on_many_partitions(): void
    {
        $topicName = KafkaTopicWithPartitions::create('many_partitions', partitions: 64);
        $orders = new class () {
            private array $placed = [];

            #[KafkaConsumer('orders_consumer', topics: "reference('ordersTopic').getTopics()")]
            public function place(string $order): void
            {
                $this->placed[] = $order;
            }

            #[QueryHandler('orders.placed')]
            public function placed(): array
            {
                $placed = $this->placed;
                sort($placed, SORT_NATURAL);

                return $placed;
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
            extensionObjects: [KafkaPublisherConfiguration::createWithDefaults($topicName)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $publisher = $ecotone->getGateway(MessagePublisher::class);
        for ($order = 1; $order <= 20; $order++) {
            $publisher->sendWithMetadata(data: "order-{$order}", sourceMediaType: 'text/plain', metadata: [KafkaHeader::KAFKA_TARGET_PARTITION_KEY_HEADER_NAME => "order-{$order}"]);
        }

        $ecotone->run('orders_consumer', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame($this->orders(20), $ecotone->sendQueryWithRouting('orders.placed'));
    }

    #[DataProvider('reportingTheEndOfAPartition')]
    public function test_consumer_whose_application_sets_whether_the_end_of_a_partition_is_reported_handles_every_message_waiting_on_many_partitions(string $reported): void
    {
        $ecotone = $this->bootstrapOrders(
            KafkaTopicWithPartitions::create('many_partitions', partitions: 64),
            consumerConfiguration: KafkaConsumerConfiguration::createWithDefaults('orders')->setConfiguration('enable.partition.eof', $reported),
        );
        $this->placeOrders($ecotone, 20);

        $ecotone->run('orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 20, executionTimeLimitInMilliseconds: 3000));
        $this->placeOrders($ecotone, orders: 10, firstOrder: 21);
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame($this->orders(30), $ecotone->sendQueryWithRouting('orders.placed'));
    }

    public static function reportingTheEndOfAPartition(): iterable
    {
        yield 'reported' => ['true'];
        yield 'not reported' => ['false'];
    }

    private function bootstrapOrders(string $topicName, int $receiveTimeoutInMilliseconds = KafkaConsumerConfiguration::DEFAULT_RECEIVE_TIMEOUT, ?KafkaConsumerConfiguration $consumerConfiguration = null): FlowTestSupport
    {
        $orders = new class () {
            private array $placed = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                $this->placed[] = $order;
            }

            #[QueryHandler('orders.placed')]
            public function placed(): array
            {
                $placed = $this->placed;
                sort($placed, SORT_NATURAL);

                return $placed;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            [$orders::class],
            [$orders, KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: [
                KafkaMessageChannelBuilder::create('orders', topicName: $topicName, messageGroupId: $topicName)
                    ->withReceiveTimeout($receiveTimeoutInMilliseconds),
                ...($consumerConfiguration === null ? [] : [$consumerConfiguration]),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            initialTime: new DateTimeImmutable(self::STARTED_AT),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function placeOrders(FlowTestSupport $ecotone, int $orders, int $firstOrder = 1): void
    {
        for ($order = $firstOrder; $order < $firstOrder + $orders; $order++) {
            $ecotone->sendCommandWithRouting('order.place', "order-{$order}", metadata: [KafkaHeader::KAFKA_TARGET_PARTITION_KEY_HEADER_NAME => "order-{$order}"]);
        }
    }

    private function orders(int $orders): array
    {
        return array_map(static fn (int $order): string => "order-{$order}", range(1, $orders));
    }
}
