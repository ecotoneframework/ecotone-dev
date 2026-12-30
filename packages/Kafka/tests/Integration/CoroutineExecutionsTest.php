<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use ArrayObject;
use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\Gateway\MessagePublisher;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaConsumer;
use Ecotone\Api\Kafka\KafkaConsumerConfiguration;
use Ecotone\Api\Kafka\KafkaHeader;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Kafka\KafkaPublisherConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Kafka\Configuration\TopicConfiguration;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RdKafka\TopicPartition;
use RuntimeException;
use Stringable;
use Swoole\Coroutine;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Kafka\ConnectionTestCase;
use Test\Ecotone\Kafka\KafkaTopicWithPartitions;
use Throwable;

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
#[RequiresMethod(Coroutine::class, 'create')]
final class CoroutineExecutionsTest extends TestCase
{
    private const REBALANCING_QUICKLY = ['heartbeat.interval.ms' => '300'];

    private ArrayObject $takenAndCommitted;

    protected function setUp(): void
    {
        $this->takenAndCommitted = new ArrayObject();
    }

    public function test_coroutines_publishing_to_a_topic_at_once_publish_every_message_once_with_its_own_headers(): void
    {
        $ecotone = $this->bootstrapOrders();

        CoroutineTesting::runAtOnce(...$this->publishersOfOrders($ecotone, publishers: 4, ordersOfEachPublisher: 25));
        $ecotone->run('coroutine_orders', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 100, executionTimeLimitInMilliseconds: 15000));

        $this->assertEquals($this->ordersWithTheirTenants(publishers: 4, ordersOfEachPublisher: 25), $ecotone->sendQueryWithRouting('order.placed'));
    }

    public function test_consumer_of_a_topic_with_several_partitions_handles_its_messages_at_once_on_the_coroutines_passed_when_running_it_each_once_and_in_order_of_its_partition_key(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 4));
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 5);

        $ecotone->run('shipments', $this->untilEveryMessageIsHandled()->withCoroutines(4));

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
        $this->assertGreaterThan(1, $ecotone->sendQueryWithRouting('parcel.mostShippedAtOnce'));
    }

    public function test_consumer_of_a_topic_with_several_partitions_handles_its_messages_at_once_on_the_coroutines_of_its_polling_metadata(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 3), configurations: [PollingMetadata::create('shipments')->withCoroutines(3)]);
        $this->shipParcels($ecotone, customers: 6, parcelsOfEachCustomer: 6);

        $ecotone->run('shipments', $this->untilEveryMessageIsHandled());

        $this->assertSame($this->parcelsOfCustomers(customers: 6, parcelsOfEachCustomer: 6), $ecotone->sendQueryWithRouting('parcel.shipped'));
        $this->assertGreaterThan(1, $ecotone->sendQueryWithRouting('parcel.mostShippedAtOnce'));
    }

    public function test_consumer_run_by_the_console_command_handles_the_messages_of_a_topic_with_several_partitions_at_once_on_its_coroutines_option(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 4));
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 5);

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'shipments', 'coroutines' => 4, 'handledMessageLimit' => '1000', 'executionTimeLimit' => 15000]);

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
        $this->assertGreaterThan(1, $ecotone->sendQueryWithRouting('parcel.mostShippedAtOnce'));
    }

    public function test_consumer_on_coroutines_stopped_before_handling_every_message_continues_with_the_next_run_without_handling_any_message_twice(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 4));
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 5);

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 30000)->withCoroutines(4));
        $this->assertLessThan(40, array_sum(array_map(count(...), $ecotone->sendQueryWithRouting('parcel.shipped'))));
        $ecotone->run('shipments', $this->untilEveryMessageIsHandled()->withCoroutines(4));

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
        $this->assertSame([], $this->offsetsLoggedAsCommittedMoreThanOnce());
    }

    public function test_consumer_on_coroutines_finishes_every_message_without_waiting_for_the_broker_to_confirm_its_commit(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 4));
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 5);

        $ecotone->run('shipments', $this->untilEveryMessageIsHandled()->withCoroutines(4));

        $this->assertSame(40, $this->messagesFinishedBeforeTheirCommitWasConfirmed());
        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    public function test_consumer_alone_in_its_process_finishes_every_message_only_after_the_broker_confirmed_its_commit(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 2));
        $this->shipParcels($ecotone, customers: 4, parcelsOfEachCustomer: 3);

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 12, executionTimeLimitInMilliseconds: 30000));

        $this->assertSame(0, $this->messagesFinishedBeforeTheirCommitWasConfirmed());
        $this->assertSame($this->parcelsOfCustomers(customers: 4, parcelsOfEachCustomer: 3), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    public function test_consumer_on_coroutines_whose_commit_is_confirmed_after_it_handled_a_newer_message_commits_that_message_when_it_stops_so_the_next_run_handles_none_twice(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 16), commitIntervalInMessages: 2);
        $this->shipParcels($ecotone, customers: 32, parcelsOfEachCustomer: 3);

        $ecotone->run('shipments', $this->untilEveryMessageIsHandled()->withCoroutines(16));
        $ecotone->run('shipments', $this->untilEveryMessageIsHandled()->withCoroutines(16));

        $this->assertSame($this->parcelsOfCustomers(customers: 32, parcelsOfEachCustomer: 3), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    public function test_consumer_on_coroutines_whose_commit_is_refused_by_the_broker_reports_it_and_loses_no_message(): void
    {
        $ecotone = $this->bootstrapShipments(
            KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 2),
            consumerSettings: ['session.timeout.ms' => '6000', 'max.poll.interval.ms' => '6000'],
            outlastingThePollIntervalOnceFor: 'parcel-1-2',
        );
        $this->shipParcels($ecotone, customers: 4, parcelsOfEachCustomer: 3);

        try {
            $ecotone->run('shipments', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1000, executionTimeLimitInMilliseconds: 25000)->withCoroutines(2));
        } catch (Throwable) {
        }
        $ecotone->run('shipments', $this->untilEveryMessageIsHandled()->withCoroutines(2));

        $this->assertGreaterThan(0, $this->commitsRefusedInTheAnswerOfTheBroker());
        $this->assertSame(
            $this->parcelsOfCustomers(customers: 4, parcelsOfEachCustomer: 3),
            array_map(static fn (array $parcels): array => array_values(array_unique($parcels)), $ecotone->sendQueryWithRouting('parcel.shipped')),
        );
    }

    public function test_kafka_consumer_on_coroutines_stopped_before_handling_every_message_continues_with_the_next_run_without_handling_any_message_twice(): void
    {
        $ecotone = $this->bootstrapKafkaConsumerShipments();

        $ecotone->run('parcel_shipping', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 30000)->withCoroutines(4));
        $this->assertLessThan(40, array_sum(array_map(count(...), $ecotone->sendQueryWithRouting('parcel.shipped'))));
        $ecotone->run('parcel_shipping', $this->untilEveryMessageIsHandled()->withCoroutines(4));

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    public function test_consumer_on_coroutines_handles_the_messages_waiting_on_many_partitions_without_waiting_between_them(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 64), initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'));
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 2);

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 16, executionTimeLimitInMilliseconds: 1000)->withCoroutines(4));

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 2), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    public function test_consumer_on_coroutines_finishing_when_no_messages_are_left_handles_every_message_waiting_on_many_partitions(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 64));
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 2);

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withCoroutines(4));

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 2), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    public function test_consumer_on_more_coroutines_than_partitions_of_its_topic_handles_every_message_once_in_order(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 1));
        $this->shipParcels($ecotone, customers: 3, parcelsOfEachCustomer: 4);

        $ecotone->run('shipments', $this->untilEveryMessageIsHandled()->withCoroutines(3));

        $this->assertSame($this->parcelsOfCustomers(customers: 3, parcelsOfEachCustomer: 4), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    public function test_consumer_on_coroutines_with_cooperative_rebalancing_hands_over_only_the_partitions_that_move_and_handles_every_message_once_in_order(): void
    {
        $ecotone = $this->bootstrapShipments(
            KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 4),
            consumerSettings: ['partition.assignment.strategy' => 'cooperative-sticky'],
        );
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 5);

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 30000)->withCoroutines(4));
        $ecotone->run('shipments', $this->untilEveryMessageIsHandled()->withCoroutines(4));

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    #[DataProvider('partitionAssignmentStrategies')]
    public function test_consumer_on_coroutines_whose_members_stop_together_holding_uncommitted_messages_commits_them_so_the_next_run_handles_none_twice(array $consumerSettings): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 4), commitIntervalInMessages: 1000, consumerSettings: $consumerSettings);
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 5);

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 20, executionTimeLimitInMilliseconds: 30000)->withCoroutines(4));
        $ecotone->run('shipments', $this->untilEveryMessageIsHandled()->withCoroutines(4));

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    public static function commitIntervals(): iterable
    {
        yield 'every message' => [1];
        yield 'only when partitions are taken or the consumer stops' => [1000];
    }

    public static function partitionAssignmentStrategies(): iterable
    {
        yield 'default assignment' => [[]];
        yield 'cooperative-sticky' => [['partition.assignment.strategy' => 'cooperative-sticky']];
    }

    #[DataProvider('commitIntervals')]
    public function test_consumer_on_coroutines_whose_message_fails_with_the_release_strategy_handles_it_again_and_no_message_of_the_partitions_moved_in_the_rebalance_twice(int $commitIntervalInMessages): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 4), failingOnceFor: 'parcel-1-3', finalFailureStrategy: FinalFailureStrategy::RELEASE, commitIntervalInMessages: $commitIntervalInMessages);
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 5);

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1000, executionTimeLimitInMilliseconds: 25000, stopOnError: false)->withCoroutines(4));

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
    }

    public function test_consumer_on_coroutines_whose_message_fails_with_the_resend_strategy_handles_it_again_once(): void
    {
        $ecotone = $this->bootstrapShipments(KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 4), failingOnceFor: 'parcel-2-2', finalFailureStrategy: FinalFailureStrategy::RESEND);
        $this->shipParcels($ecotone, customers: 8, parcelsOfEachCustomer: 5);

        $ecotone->run('shipments', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1000, executionTimeLimitInMilliseconds: 15000, stopOnError: false)->withCoroutines(4));

        $shipped = $ecotone->sendQueryWithRouting('parcel.shipped');
        sort($shipped['customer-2']);
        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $shipped);
    }

    public function test_kafka_consumer_of_a_topic_with_several_partitions_handles_its_messages_at_once_on_the_coroutines_of_its_polling_metadata_each_once_and_in_order_of_its_partition_key(): void
    {
        $ecotone = $this->bootstrapKafkaConsumerShipments(PollingMetadata::create('parcel_shipping')->withCoroutines(4));

        $ecotone->run('parcel_shipping', $this->untilEveryMessageIsHandled());

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
        $this->assertGreaterThan(1, $ecotone->sendQueryWithRouting('parcel.mostShippedAtOnce'));
    }

    public function test_kafka_consumer_of_a_topic_with_several_partitions_handles_its_messages_at_once_on_the_coroutines_passed_when_running_it(): void
    {
        $ecotone = $this->bootstrapKafkaConsumerShipments();

        $ecotone->run('parcel_shipping', $this->untilEveryMessageIsHandled()->withCoroutines(4));

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
        $this->assertGreaterThan(1, $ecotone->sendQueryWithRouting('parcel.mostShippedAtOnce'));
    }

    public function test_kafka_consumer_run_by_the_console_command_handles_the_messages_of_a_topic_with_several_partitions_at_once_on_its_coroutines_option(): void
    {
        $ecotone = $this->bootstrapKafkaConsumerShipments();

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'parcel_shipping', 'coroutines' => 4, 'handledMessageLimit' => '1000', 'executionTimeLimit' => 15000]);

        $this->assertSame($this->parcelsOfCustomers(customers: 8, parcelsOfEachCustomer: 5), $ecotone->sendQueryWithRouting('parcel.shipped'));
        $this->assertGreaterThan(1, $ecotone->sendQueryWithRouting('parcel.mostShippedAtOnce'));
    }

    private function loggerOfCommits(): LoggerInterface
    {
        return new class ($this->takenAndCommitted) extends AbstractLogger {
            public function __construct(private ArrayObject $takenAndCommitted)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (str_starts_with((string) $message, 'Failed to commit message batch') && array_key_exists('error', $context)) {
                    $this->takenAndCommitted->append(['commit refused in the answer of the broker']);
                }
                if (preg_match('/^Message with id `(.+)` was acknowledged in Message Channel/', (string) $message, $acknowledged) === 1) {
                    $this->takenAndCommitted->append(['finished', $acknowledged[1]]);
                }
                if ((string) $message !== 'Message batch committed') {
                    return;
                }
                foreach ($context['topic_partitions'] as $committed) {
                    assert($committed instanceof TopicPartition);
                    $this->takenAndCommitted->append(['committed', $committed->getPartition(), $committed->getOffset()]);
                }
            }
        };
    }

    private function messagesFinishedBeforeTheirCommitWasConfirmed(): int
    {
        $taken = [];
        $nextOffsetsConfirmed = [];
        $finishedBeforeTheCommit = 0;
        foreach ($this->takenAndCommitted as $entry) {
            if ($entry[0] === 'taken') {
                $taken[$entry[3]] = [$entry[1], $entry[2]];
            }
            if ($entry[0] === 'committed') {
                $nextOffsetsConfirmed[$entry[1]] = $entry[2];
            }
            if ($entry[0] === 'finished') {
                [$partition, $offset] = $taken[$entry[1]];
                $finishedBeforeTheCommit += ($nextOffsetsConfirmed[$partition] ?? 0) <= $offset ? 1 : 0;
            }
        }

        return $finishedBeforeTheCommit;
    }

    private function commitsRefusedInTheAnswerOfTheBroker(): int
    {
        return count(array_filter($this->takenAndCommitted->getArrayCopy(), static fn (array $entry): bool => $entry[0] === 'commit refused in the answer of the broker'));
    }

    private function offsetsLoggedAsCommittedMoreThanOnce(): array
    {
        $committed = array_map(
            static fn (array $entry): string => "partition {$entry[1]} offset {$entry[2]}",
            array_filter($this->takenAndCommitted->getArrayCopy(), static fn (array $entry): bool => $entry[0] === 'committed'),
        );

        return array_keys(array_filter(array_count_values($committed), static fn (int $times): bool => $times > 1));
    }

    private function untilEveryMessageIsHandled(): ExecutionPollingMetadata
    {
        return ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1000, executionTimeLimitInMilliseconds: 15000);
    }

    /**
     * @param array<PollingMetadata|KafkaConsumerConfiguration> $configurations
     */
    private function bootstrapShipments(string $topicName, array $configurations = [], ?string $failingOnceFor = null, FinalFailureStrategy $finalFailureStrategy = FinalFailureStrategy::RESEND, int $commitIntervalInMessages = 1, array $consumerSettings = [], ?string $outlastingThePollIntervalOnceFor = null, ?DateTimeImmutable $initialTime = null): FlowTestSupport
    {
        $shipments = $this->shipments($failingOnceFor, $outlastingThePollIntervalOnceFor);
        $consumerConfiguration = KafkaConsumerConfiguration::createWithDefaults('shipments');
        foreach ([...self::REBALANCING_QUICKLY, ...$consumerSettings] as $setting => $value) {
            $consumerConfiguration = $consumerConfiguration->setConfiguration($setting, $value);
        }

        return EcotoneLite::bootstrapFlowTesting(
            [$shipments::class],
            [$shipments, KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(), 'logger' => $this->loggerOfCommits()],
            extensionObjects: [
                KafkaMessageChannelBuilder::create('shipments', topicName: $topicName, messageGroupId: $topicName)
                    ->withCommitInterval($commitIntervalInMessages)
                    ->withFinalFailureStrategy($finalFailureStrategy)
                    ->withReceiveTimeout(3000),
                $consumerConfiguration,
                ...$configurations,
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            initialTime: $initialTime,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function bootstrapKafkaConsumerShipments(PollingMetadata ...$pollingMetadata): FlowTestSupport
    {
        $topicName = KafkaTopicWithPartitions::create('coroutine_shipments', partitions: 4);
        $shipments = new class () {
            private array $shipped = [];
            private int $shippingAtOnce = 0;
            private int $mostShippedAtOnce = 0;

            #[KafkaConsumer('parcel_shipping', 'coroutine_shipments_topic')]
            public function ship(string $parcel, #[Header('customer')] string $customer): void
            {
                $this->shippingAtOnce++;
                $this->mostShippedAtOnce = max($this->mostShippedAtOnce, $this->shippingAtOnce);
                usleep(150_000);
                $this->shippingAtOnce--;
                $this->shipped[$customer][] = $parcel;
            }

            #[QueryHandler('parcel.shipped')]
            public function shipped(): array
            {
                ksort($this->shipped);

                return $this->shipped;
            }

            #[QueryHandler('parcel.mostShippedAtOnce')]
            public function mostShippedAtOnce(): int
            {
                return $this->mostShippedAtOnce;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [$shipments::class],
            [$shipments, KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: [
                KafkaPublisherConfiguration::createWithDefaults($topicName)->withHeaderMapper('*'),
                TopicConfiguration::createWithReferenceName('coroutine_shipments_topic', $topicName),
                KafkaConsumerConfiguration::createWithDefaults('parcel_shipping')->setConfiguration('heartbeat.interval.ms', self::REBALANCING_QUICKLY['heartbeat.interval.ms']),
                ...$pollingMetadata,
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $publisher = $ecotone->getGateway(MessagePublisher::class);
        for ($parcel = 1; $parcel <= 5; $parcel++) {
            for ($customer = 1; $customer <= 8; $customer++) {
                $publisher->sendWithMetadata("parcel-{$customer}-{$parcel}", 'text/plain', ['customer' => "customer-{$customer}", KafkaHeader::KAFKA_TARGET_PARTITION_KEY_HEADER_NAME => "customer-{$customer}"]);
            }
        }

        return $ecotone;
    }

    private function shipments(?string $failingOnceFor, ?string $outlastingThePollIntervalOnceFor): object
    {
        return new class (failingOnceFor: $failingOnceFor, outlastingThePollIntervalOnceFor: $outlastingThePollIntervalOnceFor, takenAndCommitted: $this->takenAndCommitted) {
            private array $shipped = [];
            private int $shippingAtOnce = 0;
            private int $mostShippedAtOnce = 0;

            public function __construct(private ?string $failingOnceFor, private ?string $outlastingThePollIntervalOnceFor, private ArrayObject $takenAndCommitted)
            {
            }

            #[Asynchronous('shipments')]
            #[CommandHandler('parcel.ship', endpointId: 'parcel.ship.endpoint')]
            public function ship(string $parcel, #[Header('customer')] string $customer, #[Header(KafkaHeader::PARTITION_HEADER_NAME)] int $partition, #[Header(KafkaHeader::OFFSET_HEADER_NAME)] int $offset, #[Header(MessageHeaders::MESSAGE_ID)] string $messageId): void
            {
                $this->takenAndCommitted->append(['taken', $partition, $offset, $messageId]);
                $this->shippingAtOnce++;
                $this->mostShippedAtOnce = max($this->mostShippedAtOnce, $this->shippingAtOnce);
                usleep(150_000);
                $this->shippingAtOnce--;
                if ($parcel === $this->outlastingThePollIntervalOnceFor) {
                    $this->outlastingThePollIntervalOnceFor = null;
                    usleep(9_000_000);
                }
                if ($parcel === $this->failingOnceFor) {
                    $this->failingOnceFor = null;

                    throw new RuntimeException("Parcel {$parcel} could not be shipped this time");
                }
                $this->shipped[$customer][] = $parcel;
            }

            #[QueryHandler('parcel.shipped')]
            public function shipped(): array
            {
                ksort($this->shipped);

                return $this->shipped;
            }

            #[QueryHandler('parcel.mostShippedAtOnce')]
            public function mostShippedAtOnce(): int
            {
                return $this->mostShippedAtOnce;
            }
        };
    }

    private function shipParcels(FlowTestSupport $ecotone, int $customers, int $parcelsOfEachCustomer): void
    {
        for ($parcel = 1; $parcel <= $parcelsOfEachCustomer; $parcel++) {
            for ($customer = 1; $customer <= $customers; $customer++) {
                $ecotone->sendCommandWithRouting('parcel.ship', "parcel-{$customer}-{$parcel}", metadata: ['customer' => "customer-{$customer}", KafkaHeader::KAFKA_TARGET_PARTITION_KEY_HEADER_NAME => "customer-{$customer}"]);
            }
        }
    }

    private function parcelsOfCustomers(int $customers, int $parcelsOfEachCustomer): array
    {
        $parcels = [];
        for ($customer = 1; $customer <= $customers; $customer++) {
            for ($parcel = 1; $parcel <= $parcelsOfEachCustomer; $parcel++) {
                $parcels["customer-{$customer}"][] = "parcel-{$customer}-{$parcel}";
            }
        }
        ksort($parcels);

        return $parcels;
    }

    private function publishersOfOrders(FlowTestSupport $ecotone, int $publishers, int $ordersOfEachPublisher): array
    {
        $coroutines = [];
        for ($publisher = 1; $publisher <= $publishers; $publisher++) {
            $coroutines[] = static function () use ($ecotone, $publisher, $ordersOfEachPublisher): void {
                for ($order = 1; $order <= $ordersOfEachPublisher; $order++) {
                    $ecotone->sendCommandWithRouting('order.register', "order-{$publisher}-{$order}", metadata: ['tenant' => "tenant-{$publisher}-{$order}"]);
                    usleep(1_000);
                }
            };
        }

        return $coroutines;
    }

    private function ordersWithTheirTenants(int $publishers, int $ordersOfEachPublisher): array
    {
        $orders = [];
        for ($publisher = 1; $publisher <= $publishers; $publisher++) {
            for ($order = 1; $order <= $ordersOfEachPublisher; $order++) {
                $orders["order-{$publisher}-{$order}"] = ["tenant-{$publisher}-{$order}"];
            }
        }

        return $orders;
    }

    private function bootstrapOrders(): FlowTestSupport
    {
        $orders = new class () {
            private array $placed = [];

            #[Asynchronous('coroutine_orders')]
            #[CommandHandler('order.register', endpointId: 'order.register.endpoint')]
            public function place(string $orderId, #[Header('tenant')] string $tenant): void
            {
                $this->placed[$orderId][] = $tenant;
            }

            #[QueryHandler('order.placed')]
            public function placed(): array
            {
                ksort($this->placed);

                return $this->placed;
            }
        };
        $topicName = 'coroutine_orders_' . Uuid::v7()->toRfc4122();

        return EcotoneLite::bootstrapFlowTesting(
            [$orders::class],
            [$orders, KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: [KafkaMessageChannelBuilder::create('coroutine_orders', topicName: $topicName, messageGroupId: $topicName)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
