<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaHeader;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Kafka\Configuration\KafkaAdmin;
use Ecotone\Test\ChannelTestSupport;
use Ecotone\Test\LicenceTesting;
use Ecotone\Test\StaticMessageBuilder;
use Ecotone\Test\StubLogger;

use function getenv;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Kafka\ConnectionTestCase;
use Test\Ecotone\Kafka\Fixture\Calendar\Calendar;
use Test\Ecotone\Kafka\Fixture\Calendar\CreateCalendar;
use Test\Ecotone\Kafka\Fixture\Calendar\MeetingHistory;
use Test\Ecotone\Kafka\Fixture\Calendar\ScheduleMeeting;
use Test\Ecotone\Kafka\Fixture\Handler\ExampleCommand;
use Test\Ecotone\Kafka\Fixture\Handler\ExampleEvent;
use Test\Ecotone\Kafka\Fixture\Handler\KafkaAsyncCommandHandler;
use Test\Ecotone\Kafka\Fixture\Handler\KafkaAsyncEventHandler;

/**
 * @internal
 */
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
final class KafkaMessageChannelTest extends TestCase
{
    public function test_connecting_to_non_existing_topic()
    {
        $channelName = 'async';

        $messaging = $this->prepareAsyncCommandHandler($channelName);

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(executionTimeLimitInMilliseconds: 1000));

        $this->assertEquals(
            [],
            $messaging->sendQueryWithRouting('consumer.getMessages')
        );
    }

    public function test_sending_and_receiving_message_from_channel()
    {
        $channelName = 'async';
        $messageId = Uuid::v7()->toRfc4122();
        $messagePayload = new ExampleCommand($messageId);

        $messaging = $this->prepareAsyncCommandHandler($channelName, $topicName = Uuid::v7()->toRfc4122());
        $metadata = [
            MessageHeaders::MESSAGE_ID => $messageId,
            MessageHeaders::TIMESTAMP => 123333,
        ];

        $messaging->sendCommandWithRouting('execute.example_command', $messagePayload, metadata: $metadata);
        /** Consumer not yet run */
        $this->assertEquals(
            [],
            $messaging->sendQueryWithRouting('consumer.getMessages')
        );

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));

        $receivedMessage = $messaging->sendQueryWithRouting('consumer.getMessages');
        $this->assertEquals($messagePayload, $receivedMessage[0]['payload']);
        $this->assertEquals($metadata[MessageHeaders::MESSAGE_ID], $receivedMessage[0]['headers'][MessageHeaders::MESSAGE_ID]);
        $this->assertEquals($metadata[MessageHeaders::MESSAGE_ID], $receivedMessage[0]['headers'][KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);
        $this->assertEquals($metadata[MessageHeaders::TIMESTAMP], $receivedMessage[0]['headers'][MessageHeaders::TIMESTAMP]);
        $this->assertEquals($topicName, $receivedMessage[0]['headers'][KafkaHeader::TOPIC_HEADER_NAME]);
        $this->assertEquals(0, $receivedMessage[0]['headers'][KafkaHeader::PARTITION_HEADER_NAME]);
        $this->assertEquals(0, $receivedMessage[0]['headers'][KafkaHeader::OFFSET_HEADER_NAME]);
        $this->assertEquals($channelName, $receivedMessage[0]['headers'][MessageHeaders::POLLED_CHANNEL_NAME]);
        $this->assertEquals(MediaType::createApplicationXPHPSerialized()->toString(), $receivedMessage[0]['headers'][MessageHeaders::CONTENT_TYPE]);
    }

    public function test_executing_aggregate_instance_by_command_identifier_from_correct_partition()
    {
        $channelName = 'async';
        $calendarId = Uuid::v7()->toRfc4122();

        $messaging = $this
            ->prepareAsyncCommandHandler($channelName, Uuid::v7()->toRfc4122())
            ->sendCommand(new CreateCalendar($calendarId));

        $messaging
            ->sendCommand(new ScheduleMeeting($calendarId, Uuid::v7()->toRfc4122()));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
        $meetings = $messaging->sendQueryWithRouting('calendar.getMeetings', metadata: ['aggregate.id' => $calendarId]);
        $this->assertEquals($calendarId, $meetings[0]['metadata'][KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
        $calendarHistory = $messaging->sendQueryWithRouting('meeting.getHistory');
        $this->assertCount(1, $calendarHistory);
        $this->assertEquals($calendarId, $calendarHistory[0]['metadata'][KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);
    }

    public static function metadataNamingBothIdentifiers(): iterable
    {
        yield 'identifiers of the command' => [[]];
        yield 'aggregate.id in the order the class declares' => [['aggregate.id' => ['orderId' => '1', 'lineId' => '2']]];
        yield 'aggregate.id in another order' => [['aggregate.id' => ['lineId' => '2', 'orderId' => '1']]];
    }

    #[DataProvider('metadataNamingBothIdentifiers')]
    public function test_the_record_key_of_a_command_joins_the_identifiers_in_the_alphabetical_order_of_their_names(array $metadata): void
    {
        $orderLine = new #[Aggregate] class () {
            #[Identifier]
            private string $orderId;
            #[Identifier]
            private string $lineId;
            private array $recordKeys = [];

            #[CommandHandler('orderLine.add')]
            public static function add(array $command): self
            {
                $orderLine = new self();
                $orderLine->orderId = $command['orderId'];
                $orderLine->lineId = $command['lineId'];

                return $orderLine;
            }

            #[Asynchronous('async')]
            #[CommandHandler(endpointId: 'orderLine.ship')]
            public function ship(ShipOrderLineForRecordKeyTest $command, #[Header(KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME)] string $recordKey): void
            {
                $this->recordKeys[] = $recordKey;
            }

            #[QueryHandler('orderLine.recordKeys')]
            public function recordKeys(): array
            {
                return $this->recordKeys;
            }
        };
        $topicName = Uuid::v7()->toRfc4122();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$orderLine::class],
            containerOrAvailableServices: [KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: [KafkaMessageChannelBuilder::create('async', topicName: $topicName, messageGroupId: $topicName)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->sendCommandWithRouting('orderLine.add', ['orderId' => '1', 'lineId' => '2']);

        $ecotone->sendCommand(new ShipOrderLineForRecordKeyTest(orderId: '1', lineId: '2'), metadata: $metadata);
        $ecotone->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));

        $this->assertSame(['2,1'], $ecotone->sendQueryWithRouting('orderLine.recordKeys', metadata: ['aggregate.id' => ['orderId' => '1', 'lineId' => '2']]));
    }

    public function test_kafka_sorts_names_without_case_or_underscores_and_breaks_ties_by_original_name(): void
    {
        $item = new #[Aggregate] class () {
            #[Identifier]
            private string $orders = 'orders';
            #[Identifier]
            private string $order_id = 'order_id';
            #[Identifier]
            private string $orderId = 'orderId';
            #[Identifier]
            private string $order2 = 'order2';
            #[Identifier]
            private string $order10 = 'order10';
            #[Identifier]
            private string $order1 = 'order1';
            #[Identifier]
            private string $order = 'order';
            #[Identifier]
            private string $id_b = 'id_b';
            #[Identifier]
            private string $idB = 'idB';
            #[Identifier]
            private string $ida = 'ida';
            #[Identifier]
            private string $id_a = 'id_a';
            private array $keys = [];

            #[CommandHandler('item.add')]
            public static function add(): self
            {
                return new self();
            }

            #[Asynchronous('async')]
            #[CommandHandler('item.ship', endpointId: 'item.shipping')]
            public function ship(#[Header(KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME)] string $key): void
            {
                $this->keys[] = $key;
            }

            #[QueryHandler('item.keys')]
            public function keys(): array
            {
                return $this->keys;
            }
        };
        $topic = Uuid::v7()->toRfc4122();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$item::class],
            containerOrAvailableServices: [KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection()],
            extensionObjects: [KafkaMessageChannelBuilder::create('async', topicName: $topic, messageGroupId: $topic)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $names = ['orders', 'order_id', 'orderId', 'order2', 'order10', 'order1', 'order', 'id_b', 'idB', 'ida', 'id_a'];
        $metadata = ['aggregate.id' => array_combine($names, $names)];
        $ecotone->sendCommandWithRouting('item.add');
        $ecotone->sendCommandWithRouting('item.ship', 'ship', metadata: $metadata);
        $ecotone->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['id_a,ida,idB,id_b,order,order1,order10,order2,orderId,order_id,orders'], $ecotone->sendQueryWithRouting('item.keys', metadata: $metadata));
    }

    public function test_the_record_key_of_an_event_of_an_aggregate_with_several_identifiers_names_them_all(): void
    {
        $shelf = new #[Aggregate] class () {
            use WithEvents;

            #[Identifier]
            private string $warehouse;
            #[Identifier]
            private int $shelf;

            #[CommandHandler('shelf.add')]
            public static function add(array $command): self
            {
                $shelf = new self();
                $shelf->warehouse = $command['warehouse'];
                $shelf->shelf = $command['shelf'];
                $shelf->recordThat(new ShelfAddedForRecordKeyTest());

                return $shelf;
            }
        };
        $listener = new class () {
            private array $recordKeys = [];

            #[Asynchronous('async')]
            #[EventHandler(endpointId: 'shelf.listener')]
            public function whenAdded(ShelfAddedForRecordKeyTest $event, #[Header(KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME)] string $recordKey): void
            {
                $this->recordKeys[] = $recordKey;
            }

            #[QueryHandler('shelf.recordKeys')]
            public function recordKeys(): array
            {
                return $this->recordKeys;
            }
        };
        $topicName = Uuid::v7()->toRfc4122();
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shelf::class, $listener::class],
            containerOrAvailableServices: [KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(), $listener],
            extensionObjects: [KafkaMessageChannelBuilder::create('async', topicName: $topicName, messageGroupId: $topicName)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $ecotone->sendCommandWithRouting('shelf.add', ['shelf' => 7, 'warehouse' => 'hall/Łódź']);
        $ecotone->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));

        $this->assertSame(['{"shelf":"7","warehouse":"hall/Łódź"}'], $ecotone->sendQueryWithRouting('shelf.recordKeys'));
    }

    public function test_forcing_partition_key()
    {
        $channelName = 'async';
        $calendarId = Uuid::v7()->toRfc4122();

        $messaging = $this
            ->prepareAsyncCommandHandler($channelName, Uuid::v7()->toRfc4122())
            ->sendCommand(new CreateCalendar($calendarId));

        $messaging
            ->sendCommand(
                new ScheduleMeeting($calendarId, Uuid::v7()->toRfc4122()),
                metadata: [
                    KafkaHeader::KAFKA_TARGET_PARTITION_KEY_HEADER_NAME => '123',
                ]
            );

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
        $meetings = $messaging->sendQueryWithRouting('calendar.getMeetings', metadata: ['aggregate.id' => $calendarId]);
        $this->assertEquals('123', $meetings[0]['metadata'][KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
        $calendarHistory = $messaging->sendQueryWithRouting('meeting.getHistory');
        $this->assertEquals($calendarId, $calendarHistory[0]['metadata'][KafkaHeader::KAFKA_SOURCE_PARTITION_KEY_HEADER_NAME]);
    }

    public function test_failing_to_consume_due_to_connection_failure()
    {
        $channelName = 'async';

        $messaging = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                KafkaBrokerConfiguration::class => KafkaBrokerConfiguration::createWithDefaults([
                    'wronghost:9092',
                ]), new KafkaAsyncCommandHandler(), 'logger' => $logger = StubLogger::create(),
            ],
            extensionObjects: [KafkaMessageChannelBuilder::create($channelName, topicName:$uniqueId = Uuid::v7()->toRfc4122(), messageGroupId:$uniqueId)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(executionTimeLimitInMilliseconds: 1000));

        $this->assertEmpty($messaging->sendQueryWithRouting('consumer.getMessages'));
        ;
        $this->assertNotEmpty($logger->getError());
    }

    public function test_acking_messages()
    {
        $channelName = 'async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = $this->prepareAsyncCommandHandler($channelName);

        $messaging->sendCommandWithRouting('execute.example_command', $messagePayload);
        $this->assertCount(0, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(executionTimeLimitInMilliseconds: 1000));
        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }

    public function test_a_run_of_an_idle_consumer_whose_partitions_are_assigned_stops_at_its_execution_time_limit(): void
    {
        $channelName = 'async';
        $messaging = $this->prepareAsyncCommandHandler($channelName);
        $messaging->sendCommandWithRouting('execute.example_command', new ExampleCommand(Uuid::v7()->toRfc4122()));
        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 20000));
        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $startedAt = hrtime(true);
        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(executionTimeLimitInMilliseconds: 500));

        $this->assertLessThan(5.0, (hrtime(true) - $startedAt) / 1e9);
        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }

    public function test_requeing_message_when_fails()
    {
        $channelName = 'async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = $this->prepareAsyncCommandHandler($channelName);

        $messaging->sendCommandWithRouting('execute.fail', $messagePayload, metadata: [
            'failCount' => 1,
        ]);
        $handledMessages = [];
        for ($consumerRun = 0; $consumerRun < 3 && count($handledMessages) < 2; $consumerRun++) {
            $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 2000, stopOnError: false));
            $handledMessages = $messaging->sendQueryWithRouting('consumer.getMessages');
        }

        $this->assertCount(2, $handledMessages);

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(executionTimeLimitInMilliseconds: 2000, stopOnError: false));
        $this->assertCount(2, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }

    public function test_sending_via_routing_without_payload()
    {
        $channelName = 'async';

        $messaging = $this->prepareAsyncCommandHandler($channelName);

        $messaging->sendCommandWithRouting('execute.noPayload');
        $this->assertCount(0, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));

        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
    }

    public function test_sending_via_routing_with_array_payload()
    {
        $channelName = 'async';
        $payload = ['token' => 'test'];

        $messaging = $this->prepareAsyncCommandHandler($channelName);

        $messaging->sendCommandWithRouting('execute.arrayPayload', $payload);
        $this->assertCount(0, $messaging->sendQueryWithRouting('consumer.getMessages'));

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));

        $this->assertCount(1, $messaging->sendQueryWithRouting('consumer.getMessages'));
        $this->assertEquals($payload, $messaging->sendQueryWithRouting('consumer.getMessages')[0]['payload']);
    }

    public function test_keeping_content_type_when_non_object_payload()
    {
        $channelName = 'async';
        $payload = '{"name":"johny"}';

        $messaging = $this->prepareAsyncCommandHandler($channelName);

        $messaging->sendCommandWithRouting('execute.stringPayload', $payload, MediaType::APPLICATION_JSON);

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));

        $headers = $messaging->sendQueryWithRouting('consumer.getMessages')[0]['headers'];
        $this->assertEquals(
            $headers[MessageHeaders::CONTENT_TYPE],
            MediaType::APPLICATION_JSON
        );
    }

    public function test_adding_type_id_header()
    {
        $channelName = 'async';
        $messagePayload = new ExampleCommand(Uuid::v7()->toRfc4122());

        $messaging = $this->prepareAsyncCommandHandler($channelName);

        $messaging->sendCommandWithRouting('execute.example_command', $messagePayload);
        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));

        $this->assertEquals(
            ExampleCommand::class,
            $messaging->sendQueryWithRouting('consumer.getMessages')[0]['headers'][MessageHeaders::TYPE_ID]
        );
    }

    public function test_sending_and_receiving_events()
    {
        $channelName = 'async';
        $messagePayload = new ExampleEvent(Uuid::v7()->toRfc4122());

        $messaging = $this->prepareAsyncEventHandler($channelName);

        $messaging->publishEvent($messagePayload);
        /** Consumer not yet run */
        $this->assertEquals(
            [],
            $messaging->sendQueryWithRouting('consumer.getEvents')
        );

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
        $this->assertEquals(
            [$messagePayload],
            $messaging->sendQueryWithRouting('consumer.getEvents')
        );

        $messaging->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 1000));
        $this->assertEquals(
            [$messagePayload, $messagePayload],
            $messaging->sendQueryWithRouting('consumer.getEvents')
        );
    }

    public function prepareAsyncCommandHandler(string $channelName, ?string $topicName = null): \Ecotone\Api\Lite\Test\FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [Calendar::class],
            [
                KafkaBrokerConfiguration::class => KafkaBrokerConfiguration::createWithDefaults([
                    getenv('KAFKA_DSN') ?? 'localhost:9094',
                ]), new KafkaAsyncCommandHandler(), new MeetingHistory(),
            ],
            extensionObjects: [
                KafkaMessageChannelBuilder::create($channelName, topicName:($topicName = $topicName ?: Uuid::v7()->toRfc4122()), messageGroupId:$topicName),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function prepareAsyncEventHandler(string $channelName): \Ecotone\Api\Lite\Test\FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [],
            [
                KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(), new KafkaAsyncEventHandler(),
            ],
            extensionObjects: [KafkaMessageChannelBuilder::create($channelName, topicName:$uniqueId = Uuid::v7()->toRfc4122(), messageGroupId:$uniqueId)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_two_consumers_track_positions_independently(): void
    {
        $channelName = 'kafka_channel';
        $topicName = 'test_topic_two_consumers_' . Uuid::v7()->toRfc4122();

        $handler1 = new class () {
            private array $consumed = [];

            #[InternalHandler(inputChannelName: 'kafka_channel', endpointId: 'consumer1')]
            public function handle(string $payload): void
            {
                $this->consumed[] = $payload;
            }

            #[QueryHandler('getConsumed1')]
            public function getConsumed(): array
            {
                return $this->consumed;
            }
        };

        $handler2 = new class () {
            private array $consumed = [];

            #[InternalHandler(inputChannelName: 'kafka_channel', endpointId: 'consumer2')]
            public function handle(string $payload): void
            {
                $this->consumed[] = $payload;
            }

            #[QueryHandler('getConsumed2')]
            public function getConsumed(): array
            {
                return $this->consumed;
            }
        };

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                $handler1,
                $handler2,
                KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(),
            ],
            extensionObjects: [KafkaMessageChannelBuilder::create(channelName:$channelName, topicName:$topicName, messageGroupId:$messageGroupId = $topicName)->withCommitInterval(1)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        // Send 3 messages to the Kafka topic
        $channel = ChannelTestSupport::of($ecotoneLite)->getMessageChannel($channelName);
        $channel->send(StaticMessageBuilder::withPayload('message1')->setHeader(MessageHeaders::CONTENT_TYPE, MediaType::TEXT_PLAIN)->build());
        $channel->send(StaticMessageBuilder::withPayload('message2')->setHeader(MessageHeaders::CONTENT_TYPE, MediaType::TEXT_PLAIN)->build());
        $channel->send(StaticMessageBuilder::withPayload('message3')->setHeader(MessageHeaders::CONTENT_TYPE, MediaType::TEXT_PLAIN)->build());

        // Consumer1 consumes first message
        $ecotoneLite->run('consumer1', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $this->assertEquals(['message1'], $ecotoneLite->sendQueryWithRouting('getConsumed1'));
        $this->assertEquals([], $ecotoneLite->sendQueryWithRouting('getConsumed2'));

        // Consumer2 consumes first two messages
        $ecotoneLite->run('consumer2', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotoneLite->run('consumer2', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $this->assertEquals(['message1'], $ecotoneLite->sendQueryWithRouting('getConsumed1'));
        $this->assertEquals(['message1', 'message2'], $ecotoneLite->sendQueryWithRouting('getConsumed2'));

        // Consumer1 consumes second and third messages
        $ecotoneLite->run('consumer1', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $ecotoneLite->run('consumer1', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $this->assertEquals(['message1', 'message2', 'message3'], $ecotoneLite->sendQueryWithRouting('getConsumed1'));
        $this->assertEquals(['message1', 'message2'], $ecotoneLite->sendQueryWithRouting('getConsumed2'));

        // Verify positions are tracked independently by querying Kafka committed offsets
        /** @var KafkaAdmin $kafkaAdmin */
        $kafkaAdmin = $ecotoneLite->getServiceFromContainer(KafkaAdmin::class);

        $consumer1 = $kafkaAdmin->getConsumer('consumer1', $channelName);
        $consumer2 = $kafkaAdmin->getConsumer('consumer2', $channelName);

        // Create TopicPartition objects to query committed offsets (partition 0 is default for single partition topics)
        $topicPartition = new \RdKafka\TopicPartition($topicName, 0);

        // Get committed offsets for each consumer
        $consumer1Offsets = $consumer1->getCommittedOffsets([$topicPartition], 10000);
        $consumer2Offsets = $consumer2->getCommittedOffsets([$topicPartition], 10000);

        // Verify each consumer has committed the correct offset
        // Kafka offsets point to the next message to consume, so offset 3 means 3 messages consumed (0, 1, 2)
        $this->assertEquals(3, $consumer1Offsets[0]->getOffset(), 'Consumer1 should have committed offset 3 (consumed messages 0, 1, 2)');
        $this->assertEquals(2, $consumer2Offsets[0]->getOffset(), 'Consumer2 should have committed offset 2 (consumed messages 0, 1)');
    }

    public function test_default_message_group_id(): void
    {
        $channelName = 'kafka_channel';
        $topicName = 'test_topic_two_consumers_' . Uuid::v7()->toRfc4122();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(),
            ],
            extensionObjects: [KafkaMessageChannelBuilder::create(channelName:$channelName, )->withCommitInterval(1)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        // Verify positions are tracked independently by querying Kafka committed offsets
        /** @var KafkaAdmin $kafkaAdmin */
        $kafkaAdmin = $ecotoneLite->getServiceFromContainer(KafkaAdmin::class);

        // Verify group IDs are set correctly
        $this->assertEquals(
            $channelName,
            $kafkaAdmin->getConsumerConfiguration($channelName, $channelName)->groupId
        );
        $this->assertEquals(
            $channelName . '_consumer1',
            $kafkaAdmin->getConsumerConfiguration('consumer1', $channelName)->groupId
        );
    }

    public function test_predefined_message_group_id(): void
    {
        $channelName = 'kafka_channel';
        $topicName = 'test_topic_two_consumers_' . Uuid::v7()->toRfc4122();

        $ecotoneLite = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(),
            ],
            extensionObjects: [KafkaMessageChannelBuilder::create(channelName:$channelName, messageGroupId:$messageGroupId = 'predefined_group_id', )->withCommitInterval(1)],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        // Verify positions are tracked independently by querying Kafka committed offsets
        /** @var KafkaAdmin $kafkaAdmin */
        $kafkaAdmin = $ecotoneLite->getServiceFromContainer(KafkaAdmin::class);

        // Verify group IDs are set correctly
        $this->assertEquals(
            $messageGroupId,
            $kafkaAdmin->getConsumerConfiguration($channelName, $channelName)->groupId
        );
        $this->assertEquals(
            $messageGroupId . '_consumer1',
            $kafkaAdmin->getConsumerConfiguration('consumer1', $channelName)->groupId
        );
    }

    /**
     * This test verifies that Kafka channels can be used for distributed event publishing,
     * where one service publishes events and multiple consuming services each have their own
     * consumer group to track their position independently.
     */
    public function test_streaming_channel_with_distributed_bus_using_service_map(): void
    {
        $topicName = 'distributed_events_' . Uuid::v7()->toRfc4122();

        // Publisher service
        $publisher = new class () {
            #[CommandHandler('publish.event')]
            public function publish(string $payload, \Ecotone\Api\Gateway\EventBus $eventBus): void
            {
                $eventBus->publish($payload);
            }
        };

        // Consumer 1 in service 1
        $consumer1 = new class () {
            private array $consumed = [];

            #[\Ecotone\Api\Attribute\Distributed]
            #[EventHandler('distributed.event', endpointId: 'consumer1')]
            public function handle(string $payload): void
            {
                $this->consumed[] = $payload;
            }

            #[QueryHandler('getConsumed1')]
            public function getConsumed(): array
            {
                return $this->consumed;
            }
        };

        // Consumer 2 in service 2
        $consumer2 = new class () {
            private array $consumed = [];

            #[\Ecotone\Api\Attribute\Distributed]
            #[EventHandler('distributed.event', endpointId: 'consumer2')]
            public function handle(string $payload): void
            {
                $this->consumed[] = $payload;
            }

            #[QueryHandler('getConsumed2')]
            public function getConsumed(): array
            {
                return $this->consumed;
            }
        };

        $channelName = 'distributed_events';

        // Publisher service
        $publisherService = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                $publisher,
                KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(),
            ],
            extensionObjects: [
                KafkaMessageChannelBuilder::create(channelName:$channelName, topicName:$topicName, )->withCommitInterval(1),
                \Ecotone\Api\ExtensionObject\DistributedServiceMap::initialize()->withEventMapping(channelName:$channelName, subscriptionKeys:['*']),
                ServiceConfiguration::createWithDefaults()->withServiceName('publisher-service'),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE, ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        // Consumer service 1
        $consumerService1 = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                $consumer1,
                KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(),
            ],
            extensionObjects: [
                KafkaMessageChannelBuilder::create(channelName:$channelName, topicName:$topicName, messageGroupId:'consumer1')->withCommitInterval(1),
                ServiceConfiguration::createWithDefaults()->withServiceName('service1'),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE, ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        // Consumer service 2
        $consumerService2 = EcotoneLite::bootstrapFlowTesting(
            [],
            [
                $consumer2,
                KafkaBrokerConfiguration::class => ConnectionTestCase::getConnection(),
            ],
            extensionObjects: [
                KafkaMessageChannelBuilder::create(channelName:$channelName, topicName:$topicName, messageGroupId:'consumer2')->withCommitInterval(1),
                ServiceConfiguration::createWithDefaults()->withServiceName('service2'),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE, ],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        // Publish events
        $publisherService->getDistributedBus()->publishEvent('distributed.event', 'event1');
        $publisherService->getDistributedBus()->publishEvent('distributed.event', 'event2');
        $publisherService->getDistributedBus()->publishEvent('distributed.event', 'event3');

        // Both consumers should receive all events independently
        // Using handledMessageLimit and executionTimeLimitInMilliseconds for Kafka consumer group coordination
        // executionTimeLimitInMilliseconds must comfortably exceed KafkaInboundChannelAdapter::MINIMUM_REQUIRED_TIME_FOR_LOAD_BALANCING (10000ms)
        // to leave room for more than one poll cycle - each of these consumers is a brand-new consumer group needing to
        // rebalance before it can receive any of the 3 published events.
        $consumerService1->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 20000));
        $consumerService2->run($channelName, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 20000));

        $this->assertEquals(['event1', 'event2', 'event3'], $consumerService1->sendQueryWithRouting('getConsumed1'));
        $this->assertEquals(['event1', 'event2', 'event3'], $consumerService2->sendQueryWithRouting('getConsumed2'));
    }
}

final class ShelfAddedForRecordKeyTest
{
}

final readonly class ShipOrderLineForRecordKeyTest
{
    public function __construct(public string $orderId, public string $lineId)
    {
    }
}
