<?php

declare(strict_types=1);

namespace Test\Ecotone\Kafka\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Composable\ApplicationCommands;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\Composable\ExposedCommandHandler;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaConsumer;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use RdKafka\Conf as KafkaConfiguration;
use RdKafka\Producer as KafkaProducer;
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
 * @internal
 */
final class ComposableOverKafkaTest extends ConnectionTestCase
{
    private const APPLICATION_QUEUE = 'composable_shop_app';
    private const PRINTER_QUEUE = 'composable_printer';

    private string $topicSuffix;

    protected function setUp(): void
    {
        $this->topicSuffix = Uuid::v7()->toRfc4122();
    }

    public function test_result_of_a_unit_handler_returns_as_json_to_the_asynchronous_handler_of_the_application_on_its_own_queue(): void
    {
        $printer = $this->printer();
        $shop = $this->shop($printer);

        $shop->sendCommandWithRouting('orders.place', 'order-3', MediaType::TEXT_PLAIN);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));
        self::assertSame([], $shop->sendQueryWithRouting('orders.storedTickets'));

        $shop->run(self::APPLICATION_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame([['orderId' => 'order-3', 'ticket' => 'ticket of order-3']], $shop->sendQueryWithRouting('orders.storedTickets'));
    }

    public function test_command_reaches_the_unit_with_its_envelope_and_no_header_naming_a_class(): void
    {
        $printer = $this->printer();
        $shop = $this->shop($printer);

        $shop->sendCommandWithRouting('ticket.print', 'order-1', MediaType::TEXT_PLAIN, ['tenant' => 'acme']);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));
        $headers = $printer->sendQueryWithRouting('printer.receivedHeaders');

        self::assertSame(['order-1'], $printer->sendQueryWithRouting('printer.printed'));
        self::assertSame('acme', $headers['tenant']);
        self::assertSame('text/plain', $headers[MessageHeaders::CONTENT_TYPE]);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $headers[MessageHeaders::MESSAGE_ID]);
        self::assertArrayNotHasKey(MessageHeaders::TYPE_ID, $headers);
    }

    public function test_event_published_by_the_application_is_handled_by_the_unit_subscribed_to_it(): void
    {
        $printer = $this->printer();
        $shop = $this->shop($printer);

        $shop->publishEventWithRouting('order.was_placed', 'order-2', MediaType::TEXT_PLAIN);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-2'], $printer->sendQueryWithRouting('printer.noticedOrders'));
    }

    public function test_message_put_on_the_queue_of_a_unit_by_a_foreign_sender_with_only_a_slip_and_a_content_type_is_handled(): void
    {
        $printer = $this->printer();
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());

        $configuration = new KafkaConfiguration();
        $configuration->set('bootstrap.servers', getenv('KAFKA_DSN') ?: 'localhost:9094');
        $producer = new KafkaProducer($configuration);
        $producer->newTopic(self::PRINTER_QUEUE . '_' . $this->topicSuffix)->producev(RD_KAFKA_PARTITION_UA, 0, 'order-7', null, ['routingSlip' => 'ticket.print', 'contentType' => 'text/plain']);
        $producer->flush(5000);

        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-7'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_integer_header_of_the_envelope_reaches_the_unit_from_its_decimal_text(): void
    {
        $printer = $this->printer();
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());

        $this->produce('order-8', ['routingSlip' => 'ticket.print', 'contentType' => 'text/plain', 'timestamp' => '1700000000']);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(1700000000, $printer->sendQueryWithRouting('printer.receivedHeaders')[MessageHeaders::TIMESTAMP]);
    }

    public function test_integer_header_of_the_envelope_is_sent_by_the_application_as_its_decimal_text(): void
    {
        $printer = $this->printer();
        $shop = $this->shop($printer);

        $shop->sendCommandWithRouting('ticket.print', 'order-9', MediaType::TEXT_PLAIN, ['attempt' => 3]);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame('3', $printer->sendQueryWithRouting('printer.receivedHeaders')['attempt']);
    }

    public function test_message_naming_a_handler_the_unit_does_not_export_is_rejected_and_the_next_message_is_handled(): void
    {
        $printer = $this->printer();
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());

        $this->produce('order-10', ['routingSlip' => 'ticket.shred', 'contentType' => 'text/plain']);
        $this->produce('order-11', ['routingSlip' => 'ticket.print', 'contentType' => 'text/plain']);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 5000, stopOnError: false));

        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 1000, stopOnError: false));

        self::assertSame(['order-11'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_unit_reading_a_kafka_topic_triggers_a_synchronous_command_handler_of_the_application(): void
    {
        $tickets = new class () {
            private array $issued = [];

            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $ticketId): void
            {
                $this->issued[] = $ticketId;
            }

            #[QueryHandler('ticket.issued')]
            public function issued(): array
            {
                return $this->issued;
            }
        };
        $feed = new class () {
            #[KafkaConsumer('ticket.feed', topics: "reference('feed').topic")]
            public function read(string $ticketId, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('ticket.issue', $ticketId, MediaType::TEXT_PLAIN);
            }
        };
        $queue = SimpleMessageChannelBuilder::createQueueChannel(self::APPLICATION_QUEUE);
        $shop = EcotoneLite::bootstrapFlowTesting(
            [$tickets::class],
            [$tickets],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'), $queue, ExposedCommandHandler::create('ticket.issuing', self::APPLICATION_QUEUE)],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $shop->runConsoleCommand('ecotone:composable:config', []);
        $unit = EcotoneLite::composableUnitFlowTesting(
            'feed',
            [$feed::class],
            [$feed, 'feed' => (object) ['topic' => self::PRINTER_QUEUE . '_' . $this->topicSuffix], KafkaBrokerConfiguration::class => self::getConnection()],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'), $queue, ApplicationCommands::fromJson($shop->getInMemoryConsoleWriter()->getWrittenContent())],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->produce('ticket-1', []);
        $unit->run('ticket.feed', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 10000));
        self::assertSame([], $shop->sendQueryWithRouting('ticket.issued'));
        $shop->run(self::APPLICATION_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['ticket-1'], $shop->sendQueryWithRouting('ticket.issued'));
    }

    private function produce(string $payload, array $headers): void
    {
        $configuration = new KafkaConfiguration();
        $configuration->set('bootstrap.servers', getenv('KAFKA_DSN') ?: 'localhost:9094');
        $producer = new KafkaProducer($configuration);
        $producer->newTopic(self::PRINTER_QUEUE . '_' . $this->topicSuffix)->producev(RD_KAFKA_PARTITION_UA, 0, $payload, null, $headers);
        $producer->flush(5000);
    }

    public function test_application_that_registers_no_channel_for_the_queue_of_a_unit_on_a_transport_it_cannot_derive_a_channel_for_is_refused(): void
    {
        $printer = $this->printer();

        $this->expectExceptionMessage('The composable units cannot be registered in service `composable_shop`. Composable unit `printer` listens on queue `composable_printer` over `kafka`, and this application has no message channel of that name: a `kafka` channel cannot be derived from another one, because it needs its own settings. Return the message channel builder composable unit `printer` registers for `composable_printer` from a #[ServiceContext] method of this application too, with the same settings.');

        $this->shop($printer, registersTheQueueOfTheUnit: false);
    }

    private function channel(string $queue): MessageChannelBuilder
    {
        return KafkaMessageChannelBuilder::create($queue, topicName: "{$queue}_{$this->topicSuffix}", messageGroupId: "{$queue}_{$this->topicSuffix}");
    }

    private function printer(): FlowTestSupport
    {
        $handlers = new class () {
            private array $printed = [];

            private array $noticedOrders = [];

            private array $receivedHeaders = [];

            #[Asynchronous('composable_printer')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $orderId, #[Headers] array $headers): void
            {
                $this->printed[] = $orderId;
                $this->receivedHeaders = $headers;
            }

            #[Asynchronous('composable_printer')]
            #[EventHandler('order.was_placed', endpointId: 'printer.whenOrderWasPlaced')]
            public function whenOrderWasPlaced(string $orderId): void
            {
                $this->noticedOrders[] = $orderId;
            }

            #[Asynchronous('composable_printer')]
            #[InternalHandler('printer.render', endpointId: 'printer.render.endpoint')]
            public function render(array $order): array
            {
                return ['orderId' => $order['orderId'], 'ticket' => 'ticket of ' . $order['orderId']];
            }

            #[QueryHandler('printer.printed')]
            public function printed(): array
            {
                return $this->printed;
            }

            #[QueryHandler('printer.noticedOrders')]
            public function noticedOrders(): array
            {
                return $this->noticedOrders;
            }

            #[QueryHandler('printer.receivedHeaders')]
            public function receivedHeaders(): array
            {
                return $this->receivedHeaders;
            }
        };
        $jsonConverter = $this->jsonConverter();

        return EcotoneLite::composableUnitFlowTesting(
            'printer',
            [$handlers::class, $jsonConverter::class],
            [$handlers, $jsonConverter, ...[KafkaBrokerConfiguration::class => self::getConnection()]],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop')->withDefaultErrorChannel('errorChannel'),
                $this->channel(self::PRINTER_QUEUE),
                $this->channel(self::APPLICATION_QUEUE),
                ErrorHandlerConfiguration::createWithDeadLetterChannel('errorChannel', RetryTemplateBuilder::fixedBackOff(0)->maxRetries(1), 'deadLetter'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
                SimpleMessageChannelBuilder::createQueueChannel('deadLetter'),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function shop(FlowTestSupport $printer, bool $registersTheQueueOfTheUnit = true): FlowTestSupport
    {
        $handlers = new class () {
            private array $storedTickets = [];

            #[CommandHandler('orders.place', outputChannelName: 'orders.fulfil')]
            public function place(string $orderId): array
            {
                return ['orderId' => $orderId];
            }

            #[Orchestrator('orders.fulfil')]
            public function fulfil(): array
            {
                return ['printer.render', 'orders.storeTicket'];
            }

            #[Asynchronous('composable_shop_app')]
            #[InternalHandler('orders.storeTicket', endpointId: 'orders.storeTicket.endpoint')]
            public function storeTicket(array $ticket): void
            {
                $this->storedTickets[] = $ticket;
            }

            #[QueryHandler('orders.storedTickets')]
            public function storedTickets(): array
            {
                return $this->storedTickets;
            }
        };
        $jsonConverter = $this->jsonConverter();
        $printer->runConsoleCommand('ecotone:composable:config', []);

        return EcotoneLite::bootstrapFlowTesting(
            [$handlers::class, $jsonConverter::class],
            [$handlers, $jsonConverter, ...[KafkaBrokerConfiguration::class => self::getConnection()]],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                $this->channel(self::APPLICATION_QUEUE),
                ...($registersTheQueueOfTheUnit ? [$this->channel(self::PRINTER_QUEUE)] : []),
                ComposableUnit::fromJson($printer->getInMemoryConsoleWriter()->getWrittenContent()),
            ],
            enabledModules: [ModulePackageList::KAFKA_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function jsonConverter(): object
    {
        return new #[MediaTypeConverter] class () implements PayloadConverter {
            public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
            {
                return ($sourceMediaType->isCompatibleWith(MediaType::createApplicationJson()) && $targetMediaType->isCompatibleWith(MediaType::createApplicationXPHP()) && $targetType->isArrayButNotClassBasedCollection())
                    || ($sourceType->isArrayButNotClassBasedCollection() && $sourceMediaType->isCompatibleWith(MediaType::createApplicationXPHP()) && $targetMediaType->isCompatibleWith(MediaType::createApplicationJson()));
            }

            public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
            {
                return $targetMediaType->isCompatibleWith(MediaType::createApplicationJson())
                    ? json_encode($source, JSON_THROW_ON_ERROR)
                    : json_decode($source, true, flags: JSON_THROW_ON_ERROR);
            }
        };
    }
}
