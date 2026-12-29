<?php

declare(strict_types=1);

namespace Test\Ecotone\Sqs\Integration;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Sqs\SqsBackedMessageChannelBuilder;
use Ecotone\Api\Sqs\SqsConnectionFactory;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\Sqs\ConnectionTestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ComposableOverSqsTest extends ConnectionTestCase
{
    private const APPLICATION_QUEUE = 'composable_shop_app';
    private const PRINTER_QUEUE = 'composable_printer';

    protected function setUp(): void
    {
        $context = $this->getConnectionFactory()->createContext();
        foreach ([self::APPLICATION_QUEUE, self::PRINTER_QUEUE] as $queue) {
            try {
                $context->deleteQueue($context->createQueue($queue));
            } catch (Throwable) {
            }
        }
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

    public function test_application_that_registers_no_channel_for_the_queue_of_a_unit_reaches_it_on_the_connection_of_its_own_channel(): void
    {
        $printer = $this->printer();
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());
        $shop = $this->shop($printer, registersTheQueueOfTheUnit: false);

        $shop->sendCommandWithRouting('ticket.print', 'order-4', MediaType::TEXT_PLAIN);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-4'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_command_for_a_unit_whose_queue_does_not_exist_yet_fails_at_the_application(): void
    {
        $shop = $this->shop($this->printer(), registersTheQueueOfTheUnit: false);

        $this->expectExceptionMessage("Channel 'composable_printer' requires its destination to exist, but queue 'composable_printer' does not exist on SQS connection");

        $shop->sendCommandWithRouting('ticket.print', 'order-1', MediaType::TEXT_PLAIN);
    }

    public function test_message_put_on_the_queue_of_a_unit_by_a_foreign_sender_with_only_a_slip_and_a_content_type_is_handled(): void
    {
        $printer = $this->printer();
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());

        $context = $this->getConnectionFactory()->createContext();
        $context->getSqsClient()->sendMessage([
            'QueueUrl' => $context->getQueueUrl($context->createQueue(self::PRINTER_QUEUE)),
            'MessageBody' => 'order-7',
            'MessageAttributes' => ['Headers' => ['DataType' => 'String', 'StringValue' => json_encode([[], ['routingSlip' => 'ticket.print', 'contentType' => 'text/plain']], JSON_THROW_ON_ERROR)]],
        ]);

        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-7'], $printer->sendQueryWithRouting('printer.printed'));
    }

    private function channel(string $queue): MessageChannelBuilder
    {
        return SqsBackedMessageChannelBuilder::create($queue);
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
            [$handlers, $jsonConverter, ...[SqsConnectionFactory::class => $this->getConnectionFactory()]],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                $this->channel(self::PRINTER_QUEUE),
                $this->channel(self::APPLICATION_QUEUE),
            ],
            enabledModules: [ModulePackageList::SQS_PACKAGE],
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
            [$handlers, $jsonConverter, ...[SqsConnectionFactory::class => $this->getConnectionFactory()]],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop'),
                $this->channel(self::APPLICATION_QUEUE),
                ...($registersTheQueueOfTheUnit ? [$this->channel(self::PRINTER_QUEUE)] : []),
                ComposableUnit::fromJson($printer->getInMemoryConsoleWriter()->getWrittenContent()),
            ],
            enabledModules: [ModulePackageList::SQS_PACKAGE],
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
