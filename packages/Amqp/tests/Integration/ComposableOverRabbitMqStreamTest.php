<?php

declare(strict_types=1);

namespace Test\Ecotone\Amqp\Integration;

use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Amqp\AmqpStreamChannelBuilder;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use Symfony\Component\Uid\Uuid;
use Test\Ecotone\Amqp\AmqpMessagingTestCase;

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
final class ComposableOverRabbitMqStreamTest extends AmqpMessagingTestCase
{
    private const APPLICATION_QUEUE = 'composable_shop_app';
    private const PRINTER_QUEUE = 'composable_printer';

    private string $streamSuffix;

    public function setUp(): void
    {
        parent::setUp();

        if (getenv('AMQP_IMPLEMENTATION') !== 'lib') {
            $this->markTestSkipped('Stream tests require AMQP lib');
        }
        $this->streamSuffix = Uuid::v7()->toRfc4122();
    }

    public function test_result_of_a_unit_handler_returns_as_json_to_the_asynchronous_handler_of_the_application_on_its_own_stream(): void
    {
        $printer = $this->printer();
        $shop = $this->shop($printer);

        $shop->sendCommandWithRouting('orders.place', 'order-3', MediaType::TEXT_PLAIN);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));
        self::assertSame([], $shop->sendQueryWithRouting('orders.storedTickets'));

        $shop->run(self::APPLICATION_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame([['orderId' => 'order-3', 'ticket' => 'ticket of order-3']], $shop->sendQueryWithRouting('orders.storedTickets'));
    }

    public function test_command_reaches_the_unit_once_with_its_envelope_and_no_header_naming_a_class(): void
    {
        $printer = $this->printer();
        $shop = $this->shop($printer);

        $shop->sendCommandWithRouting('ticket.print', 'order-1', MediaType::TEXT_PLAIN, ['tenant' => 'acme']);
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 1000));
        $headers = $printer->sendQueryWithRouting('printer.receivedHeaders');

        self::assertSame(['order-1'], $printer->sendQueryWithRouting('printer.printed'));
        self::assertSame('acme', $headers['tenant']);
        self::assertSame('text/plain', $headers[MessageHeaders::CONTENT_TYPE]);
        self::assertArrayNotHasKey(MessageHeaders::TYPE_ID, $headers);
    }

    public function test_message_published_to_the_stream_of_a_unit_by_a_foreign_sender_with_only_a_slip_and_a_content_type_is_handled(): void
    {
        $printer = $this->printer();
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());

        $this->publishToTheStreamOfThePrinter('order-7', 'ticket.print');
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000));

        self::assertSame(['order-7'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_message_naming_a_handler_the_unit_does_not_export_is_passed_over_and_the_next_message_is_handled_once(): void
    {
        $printer = $this->printer();
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup());

        $this->publishToTheStreamOfThePrinter('order-10', 'ticket.shred');
        $this->publishToTheStreamOfThePrinter('order-11', 'ticket.print');
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 5000, stopOnError: false));
        $printer->run(self::PRINTER_QUEUE, ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 3, executionTimeLimitInMilliseconds: 1000, stopOnError: false));

        self::assertSame(['order-11'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_application_that_registers_no_channel_for_the_stream_of_a_unit_is_refused(): void
    {
        $printer = $this->printer();

        $this->expectExceptionMessage('The composable units cannot be registered in service `composable_shop`. Composable unit `printer` listens on queue `composable_printer` over `amqp-stream`, and this application has no message channel of that name: a `amqp-stream` channel cannot be derived from another one, because it needs its own settings. Return the message channel builder composable unit `printer` registers for `composable_printer` from a #[ServiceContext] method of this application too, with the same settings.');

        $this->shop($printer, registersTheStreamOfTheUnit: false);
    }

    private function stream(string $queue): array
    {
        return [
            AmqpQueue::createStreamQueue("{$queue}_{$this->streamSuffix}"),
            $this->channel($queue),
        ];
    }

    private function publishToTheStreamOfThePrinter(string $payload, string $routingSlip): void
    {
        $context = self::getRabbitConnectionFactory()->createContext();
        $context->createProducer()->send(
            $context->createQueue(self::PRINTER_QUEUE . '_' . $this->streamSuffix),
            $context->createMessage($payload, ['routingSlip' => $routingSlip, 'contentType' => 'text/plain']),
        );
    }

    private function channel(string $queue): MessageChannelBuilder
    {
        return AmqpStreamChannelBuilder::create(channelName: $queue, startPosition: 'first', queueName: "{$queue}_{$this->streamSuffix}");
    }

    private function printer(): FlowTestSupport
    {
        $handlers = new class () {
            private array $printed = [];

            private array $receivedHeaders = [];

            #[Asynchronous('composable_printer')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $orderId, #[Headers] array $headers): void
            {
                $this->printed[] = $orderId;
                $this->receivedHeaders = $headers;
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
                ServiceConfiguration::createWithDefaults()->withServiceName('composable_shop')->withDefaultErrorChannel('errorChannel'),
                ...$this->stream(self::PRINTER_QUEUE),
                ...$this->stream(self::APPLICATION_QUEUE),
                ErrorHandlerConfiguration::createWithDeadLetterChannel('errorChannel', RetryTemplateBuilder::fixedBackOff(0)->maxRetries(1), 'deadLetter'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
                SimpleMessageChannelBuilder::createQueueChannel('deadLetter'),
            ],
            enabledModules: [ModulePackageList::AMQP_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function shop(FlowTestSupport $printer, bool $registersTheStreamOfTheUnit = true): FlowTestSupport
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
                ...$this->stream(self::APPLICATION_QUEUE),
                ...($registersTheStreamOfTheUnit ? $this->stream(self::PRINTER_QUEUE) : []),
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
