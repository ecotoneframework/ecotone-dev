<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpLibConnectionFactory;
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
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use Interop\Amqp\AmqpMessage;
use Interop\Amqp\Impl\AmqpQueue;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ComposableOverRabbitMqTest extends AmqpMessagingTestCase
{
    private const APPLICATION_QUEUE = 'composable_shop_app';
    private const PRINTER_QUEUE = 'composable_printer';

    public function setUp(): void
    {
        parent::setUp();
        foreach ([self::APPLICATION_QUEUE, self::PRINTER_QUEUE] as $queueName) {
            try {
                self::getRabbitConnectionFactory()->createContext()->deleteQueue(new AmqpQueue($queueName));
            } catch (Throwable) {
            }
        }
    }

    public function test_command_of_the_application_is_handled_by_the_unit_owning_it(): void
    {
        $printer = $this->printerConsumingItsQueue();
        $shop = $this->shop($printer);

        $shop->sendCommandWithRouting('ticket.print', 'order-1', MediaType::TEXT_PLAIN);
        self::assertSame([], $printer->sendQueryWithRouting('printer.printed'));

        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-1'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_command_reaches_the_unit_with_its_envelope_and_no_header_naming_a_class(): void
    {
        $printer = $this->printerConsumingItsQueue();
        $shop = $this->shop($printer);

        $shop->sendCommandWithRouting('ticket.print', 'order-1', MediaType::TEXT_PLAIN, ['tenant' => 'acme']);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));
        $headers = $printer->sendQueryWithRouting('printer.receivedHeaders');

        self::assertSame('acme', $headers['tenant']);
        self::assertSame('text/plain', $headers[MessageHeaders::CONTENT_TYPE]);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $headers[MessageHeaders::MESSAGE_ID]);
        self::assertArrayNotHasKey(MessageHeaders::TYPE_ID, $headers);
    }

    public function test_event_published_by_the_application_is_handled_by_the_unit_subscribed_to_it(): void
    {
        $printer = $this->printerConsumingItsQueue();
        $shop = $this->shop($printer);

        $shop->publishEventWithRouting('order.was_placed', 'order-2', MediaType::TEXT_PLAIN);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-2'], $printer->sendQueryWithRouting('printer.noticedOrders'));
    }

    public function test_result_of_a_unit_handler_returns_as_json_to_the_asynchronous_handler_of_the_application_on_its_own_queue(): void
    {
        $printer = $this->printerConsumingItsQueue();
        $shop = $this->shop($printer);
        $shop->run(self::APPLICATION_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());

        $shop->sendCommandWithRouting('orders.place', 'order-3', MediaType::TEXT_PLAIN);
        self::assertSame([], $shop->sendQueryWithRouting('orders.storedTickets'));

        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));
        self::assertSame([], $shop->sendQueryWithRouting('orders.storedTickets'));

        $shop->run(self::APPLICATION_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame([['orderId' => 'order-3', 'ticket' => 'ticket of order-3']], $shop->sendQueryWithRouting('orders.storedTickets'));
    }

    public function test_application_that_registers_no_channel_for_the_queue_of_a_unit_reaches_it_on_the_connection_of_its_own_rabbitmq_channel(): void
    {
        $printer = $this->printerConsumingItsQueue();
        $shop = $this->shop($printer, registersTheQueueOfTheUnit: false);

        $shop->sendCommandWithRouting('ticket.print', 'order-4', MediaType::TEXT_PLAIN);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-4'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_command_sent_inside_a_unit_reaches_a_synchronous_handler_the_application_exposed_on_its_queue(): void
    {
        $tickets = new class () {
            private array $issued = [];

            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(array $ticket): void
            {
                $this->issued[] = $ticket;
            }

            #[QueryHandler('ticket.issued')]
            public function issued(): array
            {
                return $this->issued;
            }
        };
        $importer = new class () {
            #[Asynchronous('composable_printer')]
            #[CommandHandler('import.row', endpointId: 'import.row.endpoint')]
            public function import(string $row, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('ticket.issue', ['ticketId' => $row]);
            }
        };
        $jsonConverter = $this->jsonConverter();
        $bootstrap = [
            'enabledModules' => [ModulePackageList::AMQP_PACKAGE],
            'licenceKey' => LicenceTesting::VALID_LICENCE,
        ];
        $shop = EcotoneLite::bootstrapFlowTesting(
            [$tickets::class, $jsonConverter::class],
            [$tickets, $jsonConverter, ...$this->getConnectionFactoryReferences()],
            ...$bootstrap,
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                AmqpBackedMessageChannelBuilder::create(self::APPLICATION_QUEUE),
                ExposedCommandHandler::create('ticket.issuing', self::APPLICATION_QUEUE),
            ],
        );
        $shop->run(self::APPLICATION_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());
        $shop->runConsoleCommand('ecotone:composable:config', ['endpointId' => 'ticket.issuing']);
        $unit = EcotoneLite::composableUnitFlowTesting(
            'importer',
            [$importer::class, $jsonConverter::class],
            [$importer, $jsonConverter, ...$this->getConnectionFactoryReferences()],
            ...$bootstrap,
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                AmqpBackedMessageChannelBuilder::create(self::PRINTER_QUEUE),
                ApplicationCommands::fromJson($shop->getInMemoryConsoleWriter()->getWrittenContent()),
            ],
        );

        $unit->sendCommandWithRouting('import.row', 'ticket-1', MediaType::TEXT_PLAIN);
        $unit->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));
        self::assertSame([], $shop->sendQueryWithRouting('ticket.issued'));
        $shop->run(self::APPLICATION_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1, executionTimeLimitInMilliseconds: 5000));

        self::assertSame([['ticketId' => 'ticket-1']], $shop->sendQueryWithRouting('ticket.issued'));
    }

    public function test_command_for_a_unit_whose_queue_does_not_exist_yet_fails_at_the_application(): void
    {
        $shop = $this->shop($this->printer(), registersTheQueueOfTheUnit: false);

        $this->expectExceptionMessage("Channel 'composable_printer' requires its destination to exist, but queue 'composable_printer' does not exist on AMQP connection");

        $shop->sendCommandWithRouting('ticket.print', 'order-1', MediaType::TEXT_PLAIN);
    }

    public function test_unit_that_is_not_an_ecotone_application_reads_the_envelope_and_returns_its_result_with_a_native_amqp_client(): void
    {
        $shop = $this->shop($this->printer());
        $shop->run(self::APPLICATION_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());
        $context = (new AmqpLibConnectionFactory(['dsn' => getenv('RABBIT_HOST') ?: 'amqp://guest:guest@localhost:5672/%2f']))->createContext();
        $printerQueue = $context->createQueue(self::PRINTER_QUEUE);
        $printerQueue->addFlag(AmqpQueue::FLAG_DURABLE);
        $context->declareQueue($printerQueue);

        $consumer = $context->createConsumer($printerQueue);

        $shop->sendCommandWithRouting('ticket.print', 'order-5', MediaType::TEXT_PLAIN, ['tenant' => 'acme']);
        $command = $consumer->receive(5000);
        $consumer->acknowledge($command);

        self::assertSame('order-5', $command->getBody());
        self::assertSame('ticket.print', $command->getProperties()['routingSlip']);
        self::assertSame('text/plain', $command->getProperties()['contentType']);
        self::assertSame('acme', $command->getProperties()['tenant']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $command->getProperties()['id']);
        self::assertSame('text/plain', $command->getContentType());
        self::assertSame(AmqpMessage::DELIVERY_MODE_PERSISTENT, $command->getDeliveryMode());
        self::assertSame(
            [],
            array_values(array_diff(array_keys($command->getProperties()), ['routingSlip', 'id', 'contentType', 'correlationId', 'parentId', 'timestamp', 'tenant', 'ecotone.publish_batch_id'])),
        );

        $shop->sendCommandWithRouting('orders.place', 'order-5', MediaType::TEXT_PLAIN);
        $request = $consumer->receive(5000);
        $consumer->acknowledge($request);

        self::assertSame(['orderId' => 'order-5'], json_decode($request->getBody(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('printer.render,composable_shop_app,orders.storeTicket', $request->getProperties()['routingSlip']);
        self::assertSame('application/json', $request->getProperties()['contentType']);
        self::assertSame('application/json', $request->getContentType());
        self::assertArrayNotHasKey(MessageHeaders::TYPE_ID, $request->getProperties());

        $context->createProducer()->send(
            $context->createQueue(self::APPLICATION_QUEUE),
            $context->createMessage('{"orderId":"order-5","ticket":"ticket cut by hand"}', ['routingSlip' => 'orders.storeTicket', 'contentType' => 'application/json']),
        );
        $shop->run(self::APPLICATION_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame([['orderId' => 'order-5', 'ticket' => 'ticket cut by hand']], $shop->sendQueryWithRouting('orders.storedTickets'));
    }

    public function test_message_published_to_the_queue_of_a_unit_by_a_foreign_sender_with_only_a_slip_and_a_content_type_is_handled(): void
    {
        $printer = $this->printerConsumingItsQueue();
        $context = self::getRabbitConnectionFactory()->createContext();

        $context->createProducer()->send($context->createQueue(self::PRINTER_QUEUE), $context->createMessage('order-7', ['routingSlip' => 'ticket.print', 'contentType' => 'text/plain']));
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-7'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_unit_with_handlers_on_queue_channels_of_two_transports_is_refused(): void
    {
        $handlers = new class () {
            #[Asynchronous('composable_printer')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $orderId): void
            {
            }

            #[Asynchronous('composable_printer_in_memory')]
            #[CommandHandler('ticket.reprint', endpointId: 'ticket.reprint.endpoint')]
            public function reprint(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Composable unit `printer` has handlers on queue channels of `amqp` (composable_printer) and `in-memory` (composable_printer_in_memory), and a service has one transport. Register every queue channel of the unit on the same transport.');

        EcotoneLite::composableUnitFlowTesting(
            'printer',
            [$handlers::class],
            [$handlers, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                AmqpBackedMessageChannelBuilder::create(self::PRINTER_QUEUE),
                SimpleMessageChannelBuilder::createQueueChannel('composable_printer_in_memory'),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_handlers_exposed_through_channels_of_two_transports_are_refused(): void
    {
        $tickets = new class () {
            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $ticketId): void
            {
            }

            #[CommandHandler('ticket.cancel', endpointId: 'ticket.cancelling')]
            public function cancel(string $ticketId): void
            {
            }
        };

        $this->expectExceptionMessage('Service application `composable_shop` exposes command handlers on queue channels of `amqp` (composable_shop_app) and `in-memory` (composable_shop_in_memory), and a service has one transport. Name queue channels of the same transport in every ExposedCommandHandler.');

        EcotoneLite::bootstrapFlowTesting(
            [$tickets::class],
            [$tickets, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                AmqpBackedMessageChannelBuilder::create(self::APPLICATION_QUEUE),
                SimpleMessageChannelBuilder::createQueueChannel('composable_shop_in_memory'),
                ExposedCommandHandler::create('ticket.issuing', self::APPLICATION_QUEUE),
                ExposedCommandHandler::create('ticket.cancelling', 'composable_shop_in_memory'),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_application_refuses_units_on_two_different_transports(): void
    {
        $unit = static fn (string $name, string $transport): ComposableUnit => ComposableUnit::fromArray([
            'unitVersion' => 1,
            'service' => 'composable_shop',
            'unit' => $name,
            'transport' => $transport,
            'handlers' => ["{$name}.work" => $name],
            'commands' => [],
            'subscriptions' => [],
        ]);

        $this->expectExceptionMessage('The composable units cannot be registered in service `composable_shop`. `transport-mismatch`: the units are on transports `amqp`, `in-memory`, and a service has one transport.');

        EcotoneLite::bootstrapFlowTesting(
            [],
            [...$this->getConnectionFactoryReferences()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                AmqpBackedMessageChannelBuilder::create(self::APPLICATION_QUEUE),
                SimpleMessageChannelBuilder::createQueueChannel('composable_shop_in_memory'),
                $unit('composable_printer', 'amqp'),
                $unit('composable_packer', 'in-memory'),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function printerConsumingItsQueue(): FlowTestSupport
    {
        $printer = $this->printer();
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());

        return $printer;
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
            [$handlers, $jsonConverter, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                AmqpBackedMessageChannelBuilder::create(self::PRINTER_QUEUE),
                AmqpBackedMessageChannelBuilder::create(self::APPLICATION_QUEUE),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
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
            [$handlers, $jsonConverter, ...$this->getConnectionFactoryReferences()],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                AmqpBackedMessageChannelBuilder::create(self::APPLICATION_QUEUE),
                ...($registersTheQueueOfTheUnit ? [AmqpBackedMessageChannelBuilder::create(self::PRINTER_QUEUE)] : []),
                ComposableUnit::fromJson($printer->getInMemoryConsoleWriter()->getWrittenContent()),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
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
