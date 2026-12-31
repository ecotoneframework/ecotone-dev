<?php

declare(strict_types=1);

namespace Test\Ecotone\Composable;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\Poller;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Scheduled;
use Ecotone\Api\Composable\ApplicationCommands;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\Composable\ExposedCommandHandler;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * licence Apache-2.0
 * @internal
 */
final class ComposableApplicationCommandsTest extends TestCase
{
    private const COMMANDS = [
        'applicationVersion' => 1,
        'service' => 'shop',
        'transport' => 'in-memory',
        'handlers' => ['ticket.issue' => 'shop_app'],
        'commands' => ['ticket.issue' => 'ticket.issue'],
    ];

    public function test_scheduled_method_of_a_unit_without_handlers_triggers_a_synchronous_aggregate_command_handler_of_the_application(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $shop = $this->application([$this->ticketAggregate(), $this->jsonConverter()], [$channel, ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);
        $scheduler = new class () {
            #[Scheduled(requestChannelName: 'ticket.issue', endpointId: 'nightly')]
            #[Poller(fixedRateInMilliseconds: 1)]
            public function issue(): array
            {
                return ['ticketId' => 'ticket-1', 'holder' => 'Ada'];
            }
        };
        $nightly = $this->unit([$scheduler, $this->jsonConverter()], [$channel, $this->commandsOf($shop)]);

        $nightly->run('nightly', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1));
        $shop->run('shop_app', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame('Ada', $shop->sendQueryWithRouting('ticket.holder', metadata: ['aggregate.id' => 'ticket-1']));
    }

    public function test_command_sent_inside_a_unit_handler_reaches_the_action_of_an_existing_aggregate_of_the_application(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $shop = $this->application([$this->ticketAggregate(), $this->jsonConverter()], [$channel, ExposedCommandHandler::create('ticket.renaming', 'shop_app')]);
        $importer = new class () {
            #[Asynchronous('importer')]
            #[CommandHandler('import.row', endpointId: 'import.row.endpoint')]
            public function import(string $holder, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('ticket.rename', ['ticketId' => 'ticket-1', 'holder' => $holder]);
            }
        };
        $unit = $this->unit([$importer, $this->jsonConverter()], [SimpleMessageChannelBuilder::createQueueChannel('importer'), $channel, $this->commandsOf($shop)]);
        $shop->sendCommandWithRouting('ticket.issue', ['ticketId' => 'ticket-1', 'holder' => 'Ada']);

        $unit->sendCommandWithRouting('import.row', 'Grace')->run('importer', ExecutionPollingMetadata::createWithTestingSetup());
        self::assertSame('Ada', $shop->sendQueryWithRouting('ticket.holder', metadata: ['aggregate.id' => 'ticket-1']));
        $shop->run('shop_app', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame('Grace', $shop->sendQueryWithRouting('ticket.holder', metadata: ['aggregate.id' => 'ticket-1']));
    }

    public function test_exposed_synchronous_handler_stays_synchronous_inside_the_application(): void
    {
        $shop = $this->application([$this->ticketAggregate(), $this->jsonConverter()], [SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);

        $shop->sendCommandWithRouting('ticket.issue', ['ticketId' => 'ticket-1', 'holder' => 'Ada']);

        self::assertSame('Ada', $shop->sendQueryWithRouting('ticket.holder', metadata: ['aggregate.id' => 'ticket-1']));
    }

    public function test_exposed_asynchronous_handler_is_reached_on_its_own_channel(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $issuing = $this->asynchronousIssuing();
        $shop = $this->application([$issuing], [$channel, ExposedCommandHandler::create('ticket.issuing')]);
        $unit = $this->unit([], [$channel, $this->commandsOf($shop)]);

        $unit->sendCommandWithRouting('ticket.issue', 'ticket-1', MediaType::TEXT_PLAIN);
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['ticket-1'], $shop->sendQueryWithRouting('ticket.issued'));
    }

    public function test_gateway_of_a_unit_sends_to_an_exposed_command_handler(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $issuing = $this->asynchronousIssuing();
        $shop = $this->application([$issuing], [$channel, ExposedCommandHandler::create('ticket.issuing')]);
        $unit = $this->unit([TicketIssuer::class], [$channel, $this->commandsOf($shop)]);

        $unit->getGateway(TicketIssuer::class)->issue('ticket-1');
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['ticket-1'], $shop->sendQueryWithRouting('ticket.issued'));
    }

    public function test_result_of_a_unit_returns_to_an_exposed_synchronous_handler_of_the_application(): void
    {
        $tickets = new class () {
            private array $stored = [];

            #[CommandHandler('orders.place', outputChannelName: 'orders.fulfil')]
            public function place(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator('orders.fulfil')]
            public function fulfil(): array
            {
                return ['printer.render', 'ticket.store'];
            }

            #[CommandHandler('ticket.store', endpointId: 'ticket.storing')]
            public function store(string $ticket): void
            {
                $this->stored[] = $ticket;
            }

            #[QueryHandler('ticket.stored')]
            public function stored(): array
            {
                return $this->stored;
            }
        };
        $printing = new class () {
            #[Asynchronous('printer')]
            #[InternalHandler('printer.render', endpointId: 'printer.render.endpoint')]
            public function render(string $orderId): string
            {
                return "ticket of {$orderId}";
            }
        };
        $channels = [SimpleMessageChannelBuilder::createQueueChannel('shop_app'), SimpleMessageChannelBuilder::createQueueChannel('printer')];
        $printer = $this->unit([$printing], $channels);
        $printer->runConsoleCommand('ecotone:composable:config', []);
        $shop = $this->application([$tickets], [...$channels, ExposedCommandHandler::create('ticket.storing', 'shop_app'), ComposableUnit::fromJson($printer->getInMemoryConsoleWriter()->getWrittenContent())]);

        $shop->sendCommandWithRouting('orders.place', 'order-1', MediaType::TEXT_PLAIN);
        $printer->run('printer', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['ticket of order-1'], $shop->sendQueryWithRouting('ticket.stored'));
    }

    public function test_command_the_application_did_not_expose_fails_in_the_unit_naming_how_to_expose_it(): void
    {
        $unit = $this->unit([], [SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ApplicationCommands::fromArray(self::COMMANDS)]);

        $this->expectExceptionMessage('This application is a composable unit (EcotoneLite::composableUnit()): a command sent inside it is handled by the unit itself, or by the service application when the application exposed that command handler. Handle the command in this unit, or expose the handler in the application with ExposedCommandHandler, print it there with ecotone:composable:config and pass the output to ApplicationCommands in this unit.');

        $unit->sendCommandWithRouting('ticket.cancel', 'ticket-1', MediaType::TEXT_PLAIN);
    }

    public function test_command_handler_of_the_application_that_is_not_exposed_is_rejected_when_named_from_outside(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $shop = $this->application([$this->ticketAggregate(), $this->jsonConverter()], [$channel, ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);
        $this->sendFromOutside($channel, 'ticket.rename');

        $this->expectExceptionMessage('Service application `shop` rejected a message received on `shop_app`: handler-not-exported.');

        $shop->run('shop_app', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_failure_of_an_exposed_synchronous_handler_is_the_failure_of_the_application(): void
    {
        $failing = new class () {
            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $ticketId): void
            {
                throw new RuntimeException("no seat for {$ticketId}");
            }
        };
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $shop = $this->application([$failing], [$channel, ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);
        $unit = $this->unit([], [$channel, $this->commandsOf($shop)]);
        $unit->sendCommandWithRouting('ticket.issue', 'ticket-1', MediaType::TEXT_PLAIN);

        $this->expectExceptionMessage('no seat for ticket-1');

        $shop->run('shop_app', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_failing_exposed_synchronous_handler_is_retried_then_dead_lettered(): void
    {
        $issuing = $this->issuingAfterFailures(PHP_INT_MAX);
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $shop = $this->applicationWithADeadLetter($issuing, [$channel, ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);
        $this->unit([], [$channel, $this->commandsOf($shop)])->sendCommandWithRouting('ticket.issue', 'ticket-1', MediaType::TEXT_PLAIN);

        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));

        self::assertSame(3, $shop->sendQueryWithRouting('ticket.attempts'));
        self::assertSame([], $shop->sendQueryWithRouting('ticket.issued'));
        self::assertSame('ticket-1', $shop->popRecordedMessagesFrom('deadLetter')[0]->getPayload());
    }

    public function test_dead_lettered_command_of_a_unit_put_back_on_its_queue_reaches_the_exposed_synchronous_handler(): void
    {
        $issuing = $this->issuingAfterFailures(3);
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $shop = $this->applicationWithADeadLetter($issuing, [$channel, ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);
        $this->unit([], [$channel, $this->commandsOf($shop)])->sendCommandWithRouting('ticket.issue', 'ticket-1', MediaType::TEXT_PLAIN);
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetter = $shop->popRecordedMessagesFrom('deadLetter')[0];

        $shop->sendDirectToChannel('shop_app', $deadLetter->getPayload(), $deadLetter->getHeaders()->headers());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));

        self::assertSame(['ticket-1'], $shop->sendQueryWithRouting('ticket.issued'));
        self::assertSame(4, $shop->sendQueryWithRouting('ticket.attempts'));
    }

    public function test_messages_waiting_on_a_channel_when_a_handler_is_first_exposed_through_it_are_dead_lettered_and_handled_once_put_back(): void
    {
        $handlers = new class () {
            private array $handled = [];

            #[Asynchronous('shop_app')]
            #[CommandHandler('ticket.archive', endpointId: 'ticket.archiving')]
            public function archive(string $ticketId): void
            {
                $this->handled[] = "archive {$ticketId}";
            }

            #[Asynchronous('shop_app')]
            #[CommandHandler(endpointId: 'ticket.cancelling')]
            public function cancel(TicketCancellation $command): void
            {
                $this->handled[] = 'cancel';
            }

            #[Asynchronous('shop_app')]
            #[EventHandler('ticket.was_sold', endpointId: 'ticket.notifying')]
            public function notify(string $ticketId): void
            {
                $this->handled[] = "notify {$ticketId}";
            }

            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $ticketId): void
            {
            }

            #[QueryHandler('handled')]
            public function handled(): array
            {
                return $this->handled;
            }
        };
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $this->application([$handlers], [$channel])
            ->sendCommandWithRouting('ticket.archive', 'ticket-1', MediaType::TEXT_PLAIN)
            ->sendCommand(new TicketCancellation())
            ->publishEventWithRouting('ticket.was_sold', 'ticket-2', MediaType::TEXT_PLAIN);

        $shop = $this->applicationWithADeadLetter($handlers, [$channel, ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetters = $shop->popRecordedMessagesFrom('deadLetter');
        self::assertSame([], $shop->sendQueryWithRouting('handled'));
        self::assertStringEndsWith(
            ' `ticket.archiving.target.execute` is the internal name of an asynchronous handler here, which messages carry that this application queued before it was a participant of a composed service. Put such a message back on `shop_app` from the dead letter of this application and it is handled.',
            $deadLetters[0]->getHeaders()->get('exception-message'),
        );
        foreach ($deadLetters as $deadLetter) {
            $shop->sendDirectToChannel('shop_app', $deadLetter->getPayload(), $deadLetter->getHeaders()->headers());
        }
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['archive ticket-1', 'cancel', 'notify ticket-2'], $shop->sendQueryWithRouting('handled'));
    }

    public function test_application_prints_only_the_command_handlers_it_exposes(): void
    {
        $shop = $this->application([$this->ticketAggregate(), $this->jsonConverter()], [SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ExposedCommandHandler::create('ticket.renaming', 'shop_app'), ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);

        $shop->runConsoleCommand('ecotone:composable:config', []);

        self::assertSame([
            'applicationVersion' => 1,
            'service' => 'shop',
            'transport' => 'in-memory',
            'handlers' => ['ticket.issue' => 'shop_app', 'ticket.rename' => 'shop_app'],
            'commands' => ['ticket.issue' => 'ticket.issue', 'ticket.rename' => 'ticket.rename'],
        ], json_decode($shop->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_application_prints_a_single_command_handler_by_its_endpoint_id(): void
    {
        $shop = $this->application([$this->ticketAggregate(), $this->jsonConverter()], [SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ExposedCommandHandler::create('ticket.renaming', 'shop_app'), ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);

        $shop->runConsoleCommand('ecotone:composable:config', ['endpointId' => 'ticket.issuing']);

        self::assertSame(self::COMMANDS, json_decode($shop->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_printing_an_endpoint_the_application_does_not_expose_is_refused(): void
    {
        $shop = $this->application([$this->ticketAggregate(), $this->jsonConverter()], [SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ExposedCommandHandler::create('ticket.issuing', 'shop_app')]);

        $this->expectExceptionMessage("Endpoint `ticket.renaming` is not exposed by service application `shop`, which exposes `ticket.issuing`. Return ExposedCommandHandler::create('ticket.renaming', '<queue channel>') from a #[ServiceContext] method, or pass one of the exposed endpoint ids to --endpointId.");

        $shop->runConsoleCommand('ecotone:composable:config', ['endpointId' => 'ticket.renaming']);
    }

    #[DataProvider('refusedExposures')]
    public function test_exposure_that_cannot_work_is_refused_at_boot(string $message, array $extensionObjects): void
    {
        $handlers = new class () {
            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $ticketId): void
            {
            }

            #[CommandHandler(endpointId: 'ticket.cancelling')]
            public function cancel(TicketCancellation $command): void
            {
            }

            #[CommandHandler('ticket.swap', endpointId: 'ticket.swapping')]
            public function swap(TicketIssuer $command): void
            {
            }

            #[CommandHandler('ticket print', endpointId: 'ticket.printing')]
            public function print(string $ticketId): void
            {
            }

            #[CommandHandler('shop_app', endpointId: 'ticket.clashing')]
            public function clash(string $ticketId): void
            {
            }

            #[Asynchronous('shop_app')]
            #[CommandHandler('ticket.archive', endpointId: 'ticket.archiving')]
            public function archive(string $ticketId): void
            {
            }

            #[InternalHandler('ticket.audit', endpointId: 'ticket.auditing')]
            public function audit(string $ticketId): void
            {
            }
        };

        $this->expectExceptionMessage($message);

        $this->application([$handlers], [SimpleMessageChannelBuilder::createQueueChannel('shop_app'), SimpleMessageChannelBuilder::createQueueChannel('other'), ...$extensionObjects]);
    }

    public static function refusedExposures(): iterable
    {
        yield 'unknown endpoint id' => [
            "ExposedCommandHandler names endpoint `ticket.unknown`, and service application `shop` has no #[CommandHandler] with that endpointId. Only a command handler is exposed, and by an endpointId written on it, as in #[CommandHandler('ticket.issue', endpointId: 'ticket.unknown')]: a generated one changes. Declare it on the handler, or correct the endpoint id.",
            [ExposedCommandHandler::create('ticket.unknown', 'shop_app')],
        ];
        yield 'internal handler' => [
            'ExposedCommandHandler names endpoint `ticket.auditing`, and service application `shop` has no #[CommandHandler] with that endpointId.',
            [ExposedCommandHandler::create('ticket.auditing', 'shop_app')],
        ];
        yield 'no routing key' => [
            '(endpointId `ticket.cancelling`) is exposed by service application `shop` and has no routing key, so a unit has no name to send its command by: a class name does not exist in another application. Give it one, as in #[CommandHandler(\'ticket.print\', endpointId: \'ticket.cancelling\')].',
            [ExposedCommandHandler::create('ticket.cancelling', 'shop_app')],
        ];
        yield 'routing key that is not a name' => [
            '::print (endpointId `ticket.printing`) is exposed by service application `shop` and has the routing key `ticket print`, which a unit cannot address: a name holds letters, digits, `_`, `.`, `:` and `-` only. Give it one, as in #[CommandHandler(\'ticket.print\', endpointId: \'ticket.printing\')].',
            [ExposedCommandHandler::create('ticket.printing', 'shop_app')],
        ];
        yield 'exposed twice' => [
            'Endpoint `ticket.issuing` is exposed twice in service application `shop`. A command handler is reached on exactly one queue. Keep one ExposedCommandHandler for it.',
            [ExposedCommandHandler::create('ticket.issuing', 'shop_app'), ExposedCommandHandler::create('ticket.issuing', 'other')],
        ];
        yield 'synchronous without a channel' => [
            "(endpointId `ticket.issuing`) is synchronous, so it has no queue a unit could send its command to. Name the queue channel its commands arrive on, as in ExposedCommandHandler::create('ticket.issuing', 'shop_app'): it stays synchronous for this application.",
            [ExposedCommandHandler::create('ticket.issuing')],
        ];
        yield 'asynchronous on another channel' => [
            "(endpointId `ticket.archiving`) is #[Asynchronous] on shop_app and is exposed on `other`, and a handler is reached on exactly one queue. Leave the channel out, as in ExposedCommandHandler::create('ticket.archiving'), when the handler runs on one queue channel, or remove #[Asynchronous] to expose it on `other`.",
            [ExposedCommandHandler::create('ticket.archiving', 'other')],
        ];
        yield 'channel not registered' => [
            "Endpoint `ticket.issuing` is exposed on `missing`, and service application `shop` has no queue channel of that name separate applications can share. Register one from a #[ServiceContext] method, for example AmqpBackedMessageChannelBuilder::create('missing'), or SimpleMessageChannelBuilder::createQueueChannel('missing') in tests.",
            [ExposedCommandHandler::create('ticket.issuing', 'missing')],
        ];
        yield 'channel of no single transport' => [
            'Endpoint `ticket.issuing` is exposed on `balanced`, and service application `shop` has no queue channel of that name separate applications can share.',
            [DynamicMessageChannelBuilder::createRoundRobin('balanced', ['shop_app', 'other']), ExposedCommandHandler::create('ticket.issuing', 'balanced')],
        ];
        yield 'message type that cannot be decoded' => [
            '(endpointId `ticket.swapping`) is exposed by service application `shop` and declares its message as `Test\Ecotone\Composable\TicketIssuer`, and a message from a unit carries no class name, so there is no telling which class to decode it into.',
            [ExposedCommandHandler::create('ticket.swapping', 'shop_app')],
        ];
        yield 'routing key named like a queue' => [
            'has the routing key `shop_app`, and `shop_app` is also a queue channel of service application `shop`. A routing slip is a list of names, so a name is either a handler or a queue, never both. Rename the routing key or the queue channel.',
            [ExposedCommandHandler::create('ticket.clashing', 'other')],
        ];
        yield 'unit consuming the channel' => [
            '`queue-duplicate`',
            [ExposedCommandHandler::create('ticket.issuing', 'other'), ComposableUnit::fromArray(['unitVersion' => 1, 'service' => 'shop', 'unit' => 'printer', 'transport' => 'in-memory', 'handlers' => ['printer.render' => 'other'], 'commands' => [], 'subscriptions' => []])],
        ];
        yield 'commands of the application given to the application' => [
            'Service application `shop` was given ApplicationCommands, which hold the command handlers a service application exposes to its units. Remove them here and pass them to the unit, as an extension object of EcotoneLite::composableUnit(). To expose a command handler of this application, return ExposedCommandHandler from a #[ServiceContext] method.',
            [ApplicationCommands::fromArray(self::COMMANDS)],
        ];
    }

    public function test_refusal_of_application_commands_names_every_code_and_the_way_out(): void
    {
        $this->expectExceptionMessage('The commands of the service application cannot be registered in composable unit `importer`. `service-mismatch`: they belong to service "billing", and this unit is a participant of service `shop`. `command-duplicate`: command `import.row` is handled by the service application and by this unit. Correct the handlers of this unit or the ExposedCommandHandler of the application named above, print the commands again with the console command ecotone:composable:config of the application, and pass each command once to ApplicationCommands::fromJson() or ApplicationCommands::fromArray().');

        $this->unit([$this->importing()], [SimpleMessageChannelBuilder::createQueueChannel('importer'), SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ApplicationCommands::fromArray([...self::COMMANDS, 'service' => 'billing', 'commands' => ['import.row' => 'ticket.issue']])]);
    }

    #[DataProvider('refusedApplicationCommands')]
    public function test_unit_refuses_commands_of_the_application_it_cannot_send(string $code, array $commands): void
    {
        $this->expectExceptionMessage("The commands of the service application cannot be registered in composable unit `importer`. `{$code}`: ");

        $this->unit([$this->importing()], [SimpleMessageChannelBuilder::createQueueChannel('importer'), SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ApplicationCommands::fromArray([...self::COMMANDS, ...$commands])]);
    }

    public static function refusedApplicationCommands(): iterable
    {
        yield 'version' => ['unsupported-application-version', ['applicationVersion' => 2]];
        yield 'service' => ['service-mismatch', ['service' => 'billing']];
        yield 'transport' => ['transport-mismatch', ['transport' => 'amqp']];
        yield 'handler name' => ['invalid-name', ['handlers' => ['ticket.issue' => 'shop_app', 'ticket issue' => 'shop_app']]];
        yield 'queue name' => ['invalid-name', ['handlers' => ['ticket.issue' => 'shop_app', 'ticket.rename' => 'shop app']]];
        yield 'handler of the unit' => ['handler-duplicate', ['handlers' => ['ticket.issue' => 'shop_app', 'importer.parse' => 'shop_app']]];
        yield 'command of the unit' => ['command-duplicate', ['commands' => ['import.row' => 'ticket.issue']]];
        yield 'queue of the unit' => ['queue-duplicate', ['handlers' => ['ticket.issue' => 'importer']]];
        yield 'command without its handler' => ['handler-unknown', ['commands' => ['ticket.issue' => 'ticket.rename']]];
        yield 'handler named like a queue' => ['name-collision', ['handlers' => ['ticket.issue' => 'shop_app', 'shop_app' => 'shop_app']]];
    }

    public function test_unit_given_the_same_command_twice_is_refused(): void
    {
        $this->expectExceptionMessage('`command-duplicate`: command `ticket.issue` is given twice');

        $this->unit([], [SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ApplicationCommands::fromArray(self::COMMANDS), ApplicationCommands::fromArray(self::COMMANDS)]);
    }

    public function test_unit_holds_the_commands_of_several_printed_documents(): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('shop_app');
        $shop = $this->application([$this->ticketAggregate(), $this->jsonConverter()], [$channel, ExposedCommandHandler::create('ticket.issuing', 'shop_app'), ExposedCommandHandler::create('ticket.renaming', 'shop_app')]);
        $unit = $this->unit([$this->jsonConverter()], [
            $channel,
            ApplicationCommands::fromArray(self::COMMANDS),
            ApplicationCommands::fromArray([...self::COMMANDS, 'handlers' => ['ticket.rename' => 'shop_app'], 'commands' => ['ticket.rename' => 'ticket.rename']]),
        ]);

        $unit->sendCommandWithRouting('ticket.issue', ['ticketId' => 'ticket-1', 'holder' => 'Ada'])->sendCommandWithRouting('ticket.rename', ['ticketId' => 'ticket-1', 'holder' => 'Grace']);
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame('Grace', $shop->sendQueryWithRouting('ticket.holder', metadata: ['aggregate.id' => 'ticket-1']));
    }

    public function test_commands_printed_for_rabbitmq_are_used_unchanged_over_in_memory_queues(): void
    {
        $unit = $this->unit([], [ApplicationCommands::fromArray([...self::COMMANDS, 'transport' => 'amqp'])->withInMemoryTransport()]);

        $unit->runConsoleCommand('ecotone:composable:config', []);

        self::assertSame('in-memory', json_decode($unit->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR)['transport']);
    }

    public function test_gateway_of_a_unit_expecting_a_reply_from_the_application_is_refused(): void
    {
        $this->expectExceptionMessage('Gateway method ' . TicketIssuerExpectingReply::class . '::issue sends to `ticket.issue`, a command handler of the service application, and it declares a return value. Communication between the participants of a service is asynchronous, so the caller never receives a reply. Declare the method as void, or as nullable to always receive null.');

        $this->unit([TicketIssuerExpectingReply::class], [SimpleMessageChannelBuilder::createQueueChannel('shop_app'), ApplicationCommands::fromArray(self::COMMANDS)]);
    }

    public function test_unit_exposing_a_command_handler_is_refused(): void
    {
        $this->expectExceptionMessage('Composable unit `importer` was given ExposedCommandHandler for endpoint `import.row.endpoint`, and every handler of a unit is already reachable by the service application through its queue. Remove it: the application reaches the handler with the configuration this unit prints with ecotone:composable:config.');

        $this->unit([$this->importing()], [SimpleMessageChannelBuilder::createQueueChannel('importer'), ExposedCommandHandler::create('import.row.endpoint')]);
    }

    public function test_exposing_a_command_handler_is_refused_without_an_enterprise_licence(): void
    {
        $this->expectExceptionMessage('ExposedCommandHandler requires an Ecotone Enterprise licence. Without one, remove the #[ServiceContext] method returning ExposedCommandHandler: the command handler stays reachable inside this application.');

        EcotoneLite::bootstrapFlowTesting(extensionObjects: [ExposedCommandHandler::create('ticket.issuing', 'shop_app')], enabledModules: []);
    }

    #[DataProvider('textsThatAreNoApplicationCommands')]
    public function test_text_that_is_not_the_printed_commands_is_refused(string $message, string $json): void
    {
        $this->expectExceptionMessage($message);

        ApplicationCommands::fromJson($json);
    }

    public static function textsThatAreNoApplicationCommands(): iterable
    {
        yield 'not json' => ['ApplicationCommands::fromJson() was given text that is not JSON (Syntax error). Pass the output of the console command ecotone:composable:config of the service application, unchanged', 'ticket.issue'];
        yield 'not an object' => ['ApplicationCommands::fromJson() was given JSON that is not an object. Pass the output of the console command ecotone:composable:config of the service application, unchanged.', '1'];
        yield 'configuration of a unit' => ['The configuration given to ApplicationCommands has no `applicationVersion`, so it does not hold the commands of a service application. Pass the output of the console command ecotone:composable:config of the service application, as ApplicationCommands::fromJson() of that JSON or ApplicationCommands::fromArray() of the same structure.', '{"unitVersion":1}'];
        yield 'transport that is no name' => ['The configuration given to ApplicationCommands holds `transport` that is not a text. Pass the output of the console command ecotone:composable:config of the service application, unchanged.', '{"applicationVersion":1,"service":"shop","transport":7,"handlers":{},"commands":{}}'];
        yield 'malformed section' => ['The configuration given to ApplicationCommands holds `handlers` that is not a map. Pass the output of the console command ecotone:composable:config of the service application, unchanged.', '{"applicationVersion":1,"service":"shop","transport":"amqp","handlers":"x","commands":{}}'];
    }

    private function issuingAfterFailures(int $failures): object
    {
        return new class ($failures) {
            private int $attempts = 0;
            private array $issued = [];

            public function __construct(private int $failures)
            {
            }

            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public function issue(string $ticketId): void
            {
                if (++$this->attempts <= $this->failures) {
                    throw new RuntimeException("no seat for {$ticketId}");
                }
                $this->issued[] = $ticketId;
            }

            #[QueryHandler('ticket.attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }

            #[QueryHandler('ticket.issued')]
            public function issued(): array
            {
                return $this->issued;
            }
        };
    }

    private function applicationWithADeadLetter(object $handlers, array $extensionObjects): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [$handlers::class],
            [$handlers],
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop')->withDefaultErrorChannel('errorChannel'),
                ErrorHandlerConfiguration::createWithDeadLetterChannel('errorChannel', RetryTemplateBuilder::fixedBackOff(0)->maxRetries(2), 'deadLetter'),
                InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
                SimpleMessageChannelBuilder::createQueueChannel('deadLetter'),
                ...$extensionObjects,
            ],
            enabledModules: [],
            testConfiguration: TestConfiguration::createWithDefaults()->withSpyOnChannel('deadLetter'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function sendFromOutside(MessageChannelBuilder $channel, string $routingSlip): void
    {
        EcotoneLite::bootstrapFlowTesting(extensionObjects: [$channel], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)
            ->sendDirectToChannel('shop_app', '{}', [MessageHeaders::ROUTING_SLIP => $routingSlip, MessageHeaders::CONTENT_TYPE => MediaType::APPLICATION_JSON]);
    }

    private function commandsOf(FlowTestSupport $application): ApplicationCommands
    {
        $application->runConsoleCommand('ecotone:composable:config', []);

        return ApplicationCommands::fromJson($application->getInMemoryConsoleWriter()->getWrittenContent());
    }

    private function application(array $handlers, array $extensionObjects): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            array_map(static fn (object|string $handler): string => is_object($handler) ? $handler::class : $handler, $handlers),
            array_values(array_filter($handlers, is_object(...))),
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), ...$extensionObjects],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function unit(array $handlers, array $extensionObjects): FlowTestSupport
    {
        return EcotoneLite::composableUnitFlowTesting(
            'importer',
            array_map(static fn (object|string $handler): string => is_object($handler) ? $handler::class : $handler, $handlers),
            array_values(array_filter($handlers, is_object(...))),
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), ...$extensionObjects],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function importing(): object
    {
        return new class () {
            #[Asynchronous('importer')]
            #[CommandHandler('import.row', endpointId: 'import.row.endpoint')]
            public function import(string $row): void
            {
            }

            #[Asynchronous('importer')]
            #[InternalHandler('importer.parse', endpointId: 'importer.parse.endpoint')]
            public function parse(string $row): void
            {
            }
        };
    }

    private function asynchronousIssuing(): object
    {
        return new class () {
            private array $issued = [];

            #[Asynchronous('shop_app')]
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
    }

    private function ticketAggregate(): string
    {
        return (new #[Aggregate] class () {
            #[Identifier]
            private string $ticketId;
            private string $holder;

            #[CommandHandler('ticket.issue', endpointId: 'ticket.issuing')]
            public static function issue(TicketHolder $command): self
            {
                $ticket = new self();
                $ticket->ticketId = $command->ticketId;
                $ticket->holder = $command->holder;

                return $ticket;
            }

            #[CommandHandler('ticket.rename', endpointId: 'ticket.renaming')]
            public function rename(TicketHolder $command): void
            {
                $this->holder = $command->holder;
            }

            #[QueryHandler('ticket.holder')]
            public function holder(): string
            {
                return $this->holder;
            }
        })::class;
    }

    private function jsonConverter(): object
    {
        return new #[MediaTypeConverter] class () implements PayloadConverter {
            public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
            {
                if ($targetMediaType->isCompatibleWith(MediaType::createApplicationJson())) {
                    return $sourceMediaType->isCompatibleWith(MediaType::createApplicationXPHP());
                }

                return $targetType->equals(Type::object(TicketHolder::class))
                    && ($sourceMediaType->isCompatibleWith(MediaType::createApplicationJson()) || $sourceType->isArrayButNotClassBasedCollection());
            }

            public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
            {
                if ($targetMediaType->isCompatibleWith(MediaType::createApplicationJson())) {
                    return json_encode($source, JSON_THROW_ON_ERROR);
                }

                return new TicketHolder(...(is_array($source) ? $source : json_decode($source, true, flags: JSON_THROW_ON_ERROR)));
            }
        };
    }
}

final class TicketHolder
{
    public function __construct(public readonly string $ticketId, public readonly string $holder)
    {
    }
}

final class TicketCancellation
{
}

interface TicketIssuer
{
    #[MessageGateway('ticket.issue')]
    public function issue(string $ticketId): void;
}

interface TicketIssuerExpectingReply
{
    #[MessageGateway('ticket.issue')]
    public function issue(string $ticketId): string;
}
