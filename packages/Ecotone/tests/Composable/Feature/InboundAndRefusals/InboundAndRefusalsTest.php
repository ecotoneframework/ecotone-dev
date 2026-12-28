<?php

declare(strict_types=1);

namespace Test\Ecotone\Composable\Feature\InboundAndRefusals;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class InboundAndRefusalsTest extends TestCase
{
    private const BILLING = [
        'unitVersion' => 1,
        'service' => 'shop',
        'unit' => 'billing',
        'transport' => 'in-memory',
        'handlers' => ['billing.charge' => 'billing'],
        'commands' => ['billing.charge' => 'billing.charge'],
        'subscriptions' => [],
    ];

    public function test_handler_of_a_unit_is_not_reachable_through_a_queue_it_does_not_sit_on(): void
    {
        $handler = new class () {
            private array $refunded = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
            }

            #[Asynchronous('billing_refunds')]
            #[CommandHandler('billing.refund', endpointId: 'billing.refund.endpoint')]
            public function refund(string $orderId): void
            {
                $this->refunded[] = $orderId;
            }

            #[QueryHandler('billing.refunded')]
            public function refunded(): array
            {
                return $this->refunded;
            }
        };
        $channels = $this->channelsOf(['billing', 'billing_refunds']);
        $billing = $this->unit('billing', [$handler], $channels);
        $this->sendFromOutside($channels['billing'], 'order-1', [MessageHeaders::ROUTING_SLIP => 'billing.refund', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $rejection = null;
        try {
            $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }

        self::assertStringContainsString('Composable unit `billing` rejected a message received on `billing`: handler-not-exported. Its routing slip `billing.refund` starts with `billing.refund`, which is no handler reachable through `billing`, so nothing was invoked. A handler is reached through the queue channel named in its #[Asynchronous]: send the message to that queue, or make the handler of `billing.refund` asynchronous on `billing`, and when it belongs to a composable unit print its configuration again with ecotone:composable:config and pass it to the application.', (string) $rejection);

        $billing->run('billing_refunds', ExecutionPollingMetadata::createWithTestingSetup());
        self::assertSame([], $billing->sendQueryWithRouting('billing.refunded'));
    }

    public function test_private_handler_of_the_application_named_in_a_slip_after_an_exported_one_is_rejected(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[Asynchronous('shop_app')]
            #[InternalHandler('shop.store', endpointId: 'shop.store.endpoint')]
            public function store(string $orderId): string
            {
                $this->recorded[] = "stored:{$orderId}";

                return $orderId;
            }

            #[InternalHandler('shop.audit')]
            public function audit(string $orderId): void
            {
                $this->recorded[] = "audited:{$orderId}";
            }

            #[QueryHandler('shop.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $shop = $this->application([$handler], $channels, [ComposableUnit::fromArray(self::BILLING)]);
        $this->sendFromOutside($channels['shop_app'], 'order-1', [MessageHeaders::ROUTING_SLIP => 'shop.store,shop.audit', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $rejection = null;
        try {
            $shop->run('shop_app', ExecutionPollingMetadata::createWithTestingSetup());
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }

        self::assertStringContainsString('Service application `shop` rejected a message received on `shop_app`: handler-not-exported. Its routing slip `shop.store,shop.audit` names `shop.audit`, the handler ' . $handler::class . "::audit, which runs in process only and is never invoked for a message from outside, so nothing was invoked. Make it #[Asynchronous] on a queue channel to reach it through that queue, or, when it is a command handler, name its queue channel with ExposedCommandHandler, or remove the word from the sender's routing slip.", (string) $rejection);

        self::assertSame([], $shop->sendQueryWithRouting('shop.recorded'));
    }

    public function test_message_with_a_malformed_slip_is_rejected_naming_what_a_slip_looks_like(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], $channels);
        $this->sendFromOutside($channels['billing'], 'order-1', [MessageHeaders::ROUTING_SLIP => 'billing.charge, billing.charge', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $this->expectExceptionMessage('Composable unit `billing` rejected a message received on `billing`: malformed-slip. Its routingSlip header is "billing.charge, billing.charge", and a routing slip is one or more names separated by single commas, with no empty word and no whitespace. Fix the sender so the first word is the handler to run.');

        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
    }

    #[DataProvider('malformedSlips')]
    public function test_message_with_a_slip_nobody_can_follow_is_rejected_and_nothing_runs(array $routingSlip): void
    {
        $handler = $this->appendingHandlers();
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $this->sendFromOutside($channels['billing'], 'x', [...$routingSlip, MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $rejection = null;
        try {
            $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }

        self::assertStringContainsString('Composable unit `billing` rejected a message received on `billing`: malformed-slip.', (string) $rejection);
        self::assertSame([], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public static function malformedSlips(): iterable
    {
        yield 'no slip' => [[]];
        yield 'empty word between commas' => [[MessageHeaders::ROUTING_SLIP => 'billing.append,,billing.record']];
        yield 'leading comma' => [[MessageHeaders::ROUTING_SLIP => ',billing.record']];
        yield 'trailing comma' => [[MessageHeaders::ROUTING_SLIP => 'billing.record,']];
        yield 'whitespace' => [[MessageHeaders::ROUTING_SLIP => ' billing.record']];
    }

    #[DataProvider('slipsAUnitFollows')]
    public function test_unit_follows_the_steps_of_a_slip_one_at_a_time(string $routingSlip, array $recorded): void
    {
        $channels = $this->channelsOf(['billing', 'shop_app']);
        $billing = $this->unit('billing', [$this->appendingHandlers()], $channels);
        $this->sendFromOutside($channels['billing'], 'x', [MessageHeaders::ROUTING_SLIP => $routingSlip, MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame($recorded, $billing->sendQueryWithRouting('billing.recorded'));
    }

    public static function slipsAUnitFollows(): iterable
    {
        yield 'a handler named twice runs twice' => ['billing.append,billing.append,billing.record', ['x>append>append']];
        yield 'the queue of the unit itself is a step like any other' => ['billing.append,billing,billing.record', ['x>append']];
    }

    public function test_steps_after_the_queue_of_another_participant_are_left_for_that_participant(): void
    {
        $handler = $this->appendingHandlers();
        $channels = $this->channelsOf(['billing', 'shop_app']);
        $billing = EcotoneLite::composableUnitFlowTesting(
            'billing',
            [$handler::class],
            [$handler],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), ...array_values($channels)],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withSpyOnChannel('shop_app'),
        );
        $this->sendFromOutside($channels['billing'], 'x', [MessageHeaders::ROUTING_SLIP => 'billing.append,shop_app,shop.store,shipping,shipping.pack', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
        $sent = $billing->popRecordedMessagesFrom('shop_app');

        self::assertCount(1, $sent);
        self::assertSame('x>append', $sent[0]->getPayload());
        self::assertSame('shop.store,shipping,shipping.pack', $sent[0]->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
    }

    #[DataProvider('ordersOfTwoUnits')]
    public function test_application_reports_everything_wrong_with_its_units_in_whatever_order_they_are_registered(array $units): void
    {
        $refusal = '';
        try {
            $this->application([], $this->channelsOf(['billing', 'shop_app']), array_map(ComposableUnit::fromArray(...), $units));
        } catch (Throwable $exception) {
            $refusal = $exception->getMessage();
        }

        foreach (['unsupported-unit-version', 'service-mismatch', 'handler-duplicate', 'command-duplicate'] as $problem) {
            self::assertStringContainsString("`{$problem}`: ", $refusal);
        }
        self::assertSame(4, preg_match_all('/`[a-z-]+`: /', $refusal));
    }

    public static function ordersOfTwoUnits(): iterable
    {
        $refunds = ['unitVersion' => 2, 'service' => 'warehouse', 'unit' => 'refunds', 'handlers' => ['billing.charge' => 'refunds']] + self::BILLING;

        yield 'the correct unit first' => [[self::BILLING, $refunds]];
        yield 'the correct unit last' => [[$refunds, self::BILLING]];
    }

    public function test_message_whose_slip_ends_with_a_queue_is_rejected_naming_the_missing_handler(): void
    {
        $channels = $this->channelsOf(['billing', 'shop_app']);
        $billing = $this->unit('billing', [$this->chargingHandler()], $channels);
        $this->sendFromOutside($channels['billing'], 'order-1', [MessageHeaders::ROUTING_SLIP => 'billing.charge,shop_app', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $this->expectExceptionMessage('Composable unit `billing` rejected a message received on `billing`: malformed-slip. Its routing slip `billing.charge,shop_app` ends with the queue `shop_app`, and a queue is always followed by the handler to run there. Fix the sender so a handler follows `shop_app`.');

        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
    }

    public function test_message_that_has_to_continue_to_a_queue_the_unit_has_no_channel_for_is_rejected_before_anything_runs(): void
    {
        $handler = new class () {
            private array $charged = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): string
            {
                $this->charged[] = $orderId;

                return $orderId;
            }

            #[QueryHandler('billing.charged')]
            public function charged(): array
            {
                return $this->charged;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $this->sendFromOutside($channels['billing'], 'order-1', [MessageHeaders::ROUTING_SLIP => 'billing.charge,shop_app,shop.store', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $rejection = null;
        try {
            $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }

        self::assertStringContainsString("Composable unit `billing` rejected a message received on `billing`: unknown-word. Its routing slip `billing.charge,shop_app,shop.store` names `shop_app`, which is neither a handler of composable unit `billing` nor a queue it has a message channel for, so the message would stop half way and nothing was invoked. When `shop_app` is the queue of another participant of the service, register a message channel for it here, for example AmqpBackedMessageChannelBuilder::create('shop_app'), or SimpleMessageChannelBuilder::createQueueChannel('shop_app') shared between the applications of a test. Otherwise fix the routing slip the application writes.", (string) $rejection);

        self::assertSame([], $billing->sendQueryWithRouting('billing.charged'));
    }

    #[DataProvider('slipsNamingFirstAnInternalChannelOfTheApplication')]
    public function test_message_from_outside_naming_first_an_internal_channel_of_the_application_is_rejected_and_nothing_runs(string $routingSlip, string $firstWord): void
    {
        $handler = $this->applicationWithAnExportedAndTwoPrivateHandlers();
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $shop = $this->application([$handler], $channels, [ComposableUnit::fromArray(self::BILLING)]);
        $this->sendFromOutside($channels['shop_app'], 'order-1', [MessageHeaders::ROUTING_SLIP => $routingSlip, MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $rejection = null;
        try {
            $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }

        self::assertStringContainsString("Service application `shop` rejected a message received on `shop_app`: handler-not-exported. Its routing slip `{$routingSlip}` starts with `{$firstWord}`, which is no handler reachable through `shop_app`, so nothing was invoked.", (string) $rejection);
        self::assertSame([], $shop->sendQueryWithRouting('shop.recorded'));
    }

    public static function slipsNamingFirstAnInternalChannelOfTheApplication(): iterable
    {
        yield 'execution channel of an exported handler, then a private handler' => ['shop.store.execute,shop.audit', 'shop.store.execute'];
        yield 'bus channel of a private command handler' => ['shop.secret.endpoint.target', 'shop.secret.endpoint.target'];
        yield 'execution channel of an exported handler alone' => ['shop.store.execute', 'shop.store.execute'];
    }

    public function test_message_another_participant_marked_as_its_own_is_checked_like_any_message_from_outside(): void
    {
        $handler = $this->applicationWithAnExportedAndTwoPrivateHandlers();
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $shop = $this->application([$handler], $channels, [ComposableUnit::fromArray(self::BILLING)]);
        $this->sendFromOutside($channels['shop_app'], 'order-1', [
            MessageHeaders::ROUTING_SLIP => 'shop.store.execute,shop.audit',
            MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN,
            'ecotone_composable_delivery_local' => 'service application `partner`',
        ]);

        $rejection = null;
        try {
            $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }

        self::assertStringContainsString('Service application `shop` rejected a message received on `shop_app`: handler-not-exported. Its routing slip `shop.store.execute,shop.audit` starts with `shop.store.execute`, which is no handler reachable through `shop_app`, so nothing was invoked.', (string) $rejection);
        self::assertSame([], $shop->sendQueryWithRouting('shop.recorded'));
    }

    public function test_message_from_outside_naming_first_the_execution_channel_of_a_unit_handler_is_rejected_before_anything_runs(): void
    {
        $handler = new class () {
            private array $charged = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->charged[] = $orderId;
            }

            #[QueryHandler('billing.charged')]
            public function charged(): array
            {
                return $this->charged;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $this->sendFromOutside($channels['billing'], 'order-1', [MessageHeaders::ROUTING_SLIP => 'billing.charge.endpoint.target.execute,nowhere.sink', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $rejection = null;
        try {
            $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }

        self::assertStringContainsString('Composable unit `billing` rejected a message received on `billing`: handler-not-exported. Its routing slip `billing.charge.endpoint.target.execute,nowhere.sink` starts with `billing.charge.endpoint.target.execute`, which is no handler reachable through `billing`, so nothing was invoked.', (string) $rejection);
        self::assertSame([], $billing->sendQueryWithRouting('billing.charged'));
    }

    public function test_flow_the_application_starts_itself_runs_its_asynchronous_handler_and_then_its_private_handler(): void
    {
        $handler = $this->applicationWithAnExportedAndTwoPrivateHandlers();
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $shop = $this->application([$handler], $channels, [ComposableUnit::fromArray(self::BILLING)]);

        $shop->sendDirectToChannel('shop.storeThenAudit', 'order-1');
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['stored:order-1', 'audited:order-1'], $shop->sendQueryWithRouting('shop.recorded'));
    }

    public function test_application_handler_failing_after_sending_to_a_unit_delivers_nothing(): void
    {
        $orders = new class () {
            #[CommandHandler('orders.checkout')]
            public function checkout(string $orderId, CommandBus $commandBus, EventBus $eventBus): void
            {
                $commandBus->sendWithRouting('billing.charge', $orderId, MediaType::TEXT_PLAIN);
                $eventBus->publishWithRouting('order.was_placed', $orderId, MediaType::TEXT_PLAIN);

                throw new RuntimeException('checkout failed');
            }
        };
        $handler = new class () {
            private array $received = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->received[] = $orderId;
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.was_placed', endpointId: 'billing.whenOrderWasPlaced')]
            public function when(string $orderId): void
            {
                $this->received[] = $orderId;
            }

            #[QueryHandler('billing.received')]
            public function received(): array
            {
                return $this->received;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        try {
            $shop->sendCommandWithRouting('orders.checkout', 'order-1');
            self::fail();
        } catch (RuntimeException $failure) {
            self::assertSame('checkout failed', $failure->getMessage());
        }
        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([], $billing->sendQueryWithRouting('billing.received'));
    }

    public function test_command_without_a_handler_in_the_service_names_how_the_application_reaches_a_unit(): void
    {
        $shop = $this->application([], $this->channelsOf(['billing']), [ComposableUnit::fromArray(self::BILLING)]);

        $this->expectExceptionMessage(' This application sends to composable units (ComposableUnit): a command handled by a unit is reached by its routing key only, so send it with CommandBus::sendWithRouting(), and make sure the configuration of that unit, printed with its console command ecotone:composable:config, lists the command and is the one passed to ComposableUnit.');

        $shop->sendCommandWithRouting('billing.refund', 'order-1');
    }

    public function test_command_without_a_handler_in_a_unit_names_that_a_command_stays_inside_the_unit(): void
    {
        $billing = $this->unit('billing', [$this->chargingHandler()], $this->channelsOf(['billing']));

        $this->expectExceptionMessage(' This application is a composable unit (EcotoneLite::composableUnit()): a command sent inside it is handled by the unit itself, or by the service application when the application exposed that command handler. Handle the command in this unit, or expose the handler in the application with ExposedCommandHandler, print it there with ecotone:composable:config and pass the output to ApplicationCommands in this unit.');

        $billing->sendCommandWithRouting('orders.place', 'order-1');
    }

    public function test_query_without_a_handler_in_the_application_names_that_queries_do_not_cross(): void
    {
        $shop = $this->application([], $this->channelsOf(['billing']), [ComposableUnit::fromArray(self::BILLING)]);

        $this->expectExceptionMessage(' This application sends to composable units (ComposableUnit): queries do not cross between the participants of a service, so a Query Handler is reached only inside the participant that owns it. Ask the unit with a command and continue with its result in a handler of this application, as an #[Orchestrator] returning the handler of the unit followed by a handler of this application does.');

        $shop->sendQueryWithRouting('billing.total');
    }

    public function test_query_without_a_handler_in_a_unit_names_that_a_query_stays_inside_the_unit(): void
    {
        $billing = $this->unit('billing', [$this->chargingHandler()], $this->channelsOf(['billing']));

        $this->expectExceptionMessage(' This application is a composable unit (EcotoneLite::composableUnit()): a query sent inside a unit is answered inside it and never reaches the service application or another unit. Add the Query Handler to this unit, or let the service application pass the data in the message.');

        $billing->sendQueryWithRouting('orders.total');
    }

    public function test_unit_handler_whose_name_is_not_a_name_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[InternalHandler('billing charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::charge of composable unit `billing` has the name `billing charge`, which the service application cannot address: a name holds letters, digits, `_`, `.`, `:` and `-` only. Rename the routing key, endpointId or inputChannelName.');

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_two_handlers_of_a_unit_with_one_name_are_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[InternalHandler('billing.record', endpointId: 'billing.record.endpoint')]
            public function record(string $orderId): void
            {
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.was_placed', endpointId: 'billing.record')]
            public function when(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Handlers ' . $handler::class . '::when and ' . $handler::class . '::record of composable unit `billing` both have the name `billing.record`. The service application addresses a handler by its name, so a name belongs to exactly one handler. Give one of them another routing key, endpointId or inputChannelName.');

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_event_handler_of_a_projection_in_a_unit_is_refused(): void
    {
        $projection = new #[Projection('placed_orders'), FromStream('orders')] class () {
            #[Asynchronous('billing')]
            #[EventHandler('order.was_placed', endpointId: 'billing.whenOrderWasPlaced')]
            public function when(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage($projection::class . '::when of composable unit `billing` is an event handler of a projection, and a projection is built from its event stream, so that it can be rebuilt from it: a message from the service application is in no stream. Move the projection to the application that owns the event stream, or receive the event in an #[EventHandler] of a service that records what the projection reads.');

        $this->unit('billing', [$projection], $this->channelsOf(['billing']));
    }

    public function test_unit_event_handler_listening_to_what_is_not_an_event_name_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[EventHandler('order.(placed|cancelled)', endpointId: 'billing.whenOrderChanged')]
            public function when(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Event handler ' . $handler::class . "::when of composable unit `billing` listens to `order.(placed|cancelled)`, which is not an event name the service application can publish: a class name or a regular expression does not exist in another application. Listen to the name of the event, with `*` as the only wildcard, as in #[EventHandler('order.*', endpointId: 'billing.whenOrderChanged')], and give the event class that name with #[NamedEvent('order.was_placed')].");

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_unit_handler_declaring_its_message_as_an_interface_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(Chargeable $order): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::charge of composable unit `billing` declares its message as `' . Chargeable::class . '`, and a message from the service application carries no class name, so there is no telling which class to decode it into. Declare one concrete class holding the fields this handler reads, declare `array` or `string` to receive the body without a class, or read only headers with #[Header].');

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_string_sent_as_php_serialized_to_a_unit_is_refused_at_the_sender(): void
    {
        $shop = $this->application([], $this->channelsOf(['billing']), [ComposableUnit::fromArray(self::BILLING)]);

        $this->expectExceptionMessage('Message was not sent to queue `billing`: its payload is PHP-serialized (application/x-php-serialized), and a payload crosses between the participants of a service in a language-neutral media type. Send the object itself with a converter to application/json registered, or a string with its own media type.');

        $shop->sendCommandWithRouting('billing.charge', serialize(['orderId' => 'order-1']), MediaType::APPLICATION_X_PHP_SERIALIZED);
    }

    public function test_object_sent_to_a_unit_without_a_converter_to_json_is_refused_at_the_sender(): void
    {
        $shop = $this->application([], $this->channelsOf(['billing']), [ComposableUnit::fromArray(self::BILLING)]);

        $this->expectExceptionMessage('Message was not sent to queue `billing`: its payload is stdClass and no converter turns that into application/json. A payload crosses between the participants of a service in a language-neutral media type, never PHP-serialized. Install ecotone/jms-converter, or register a #[MediaTypeConverter] for application/json, or send the payload as a string together with its media type.');

        $shop->sendCommandWithRouting('billing.charge', new stdClass());
    }

    public function test_header_that_cannot_become_text_is_refused_at_the_sender_naming_the_header(): void
    {
        $shop = $this->application([], $this->channelsOf(['billing']), [ComposableUnit::fromArray(self::BILLING)]);

        $this->expectExceptionMessage('Message was not sent to queue `billing`: its header `customer` holds stdClass, and headers cross between the participants of a service as text or numbers only. Send the header as a string, register a converter that turns it into a string or into application/json (ecotone/jms-converter does), or remove the header before sending.');

        $shop->sendCommandWithRouting('billing.charge', 'order-1', metadata: ['customer' => new stdClass()]);
    }

    public function test_application_output_channel_naming_the_queue_of_a_unit_instead_of_its_handler_is_refused_at_the_sender(): void
    {
        $handler = new class () {
            #[CommandHandler('orders.checkout', outputChannelName: 'billing')]
            public function checkout(string $orderId): string
            {
                return $orderId;
            }
        };
        $shop = $this->application([$handler], $this->channelsOf(['billing']), [ComposableUnit::fromArray(self::BILLING)]);

        $this->expectExceptionMessage('Message was not sent to queue `billing`: it has no routing slip, and `billing` is a queue of another participant of this service, which reads from the slip which of its handlers to run. Send to a handler of that participant instead of its queue: from the application, name the handler in outputChannelName, in an #[Orchestrator] or send its command; a composable unit only passes on the slip the application wrote.');

        $shop->sendCommandWithRouting('orders.checkout', 'order-1');
    }

    public function test_unit_configuration_that_is_not_json_is_refused(): void
    {
        $this->expectExceptionMessage("ComposableUnit::fromJson() was given text that is not JSON (Syntax error). Pass the output of the console command ecotone:composable:config of the unit, unchanged, for example ComposableUnit::fromJson(file_get_contents(__DIR__ . '/units/printer.json')).");

        ComposableUnit::fromJson('{"unitVersion": 1,');
    }

    public function test_unit_configuration_that_is_not_a_json_object_is_refused(): void
    {
        $this->expectExceptionMessage('ComposableUnit::fromJson() was given JSON that is not an object. Pass the output of the console command ecotone:composable:config of the unit, unchanged.');

        ComposableUnit::fromJson('"billing"');
    }

    public function test_unit_configuration_without_a_section_is_refused(): void
    {
        $this->expectExceptionMessage('The configuration given to ComposableUnit has no `handlers`, so it is not the configuration of a composable unit. Pass the output of the console command ecotone:composable:config of the unit, as ComposableUnit::fromJson() of that JSON or ComposableUnit::fromArray() of the same structure.');

        ComposableUnit::fromArray(array_diff_key(self::BILLING, ['handlers' => true]));
    }

    public function test_unit_configuration_read_from_json_without_a_section_is_refused(): void
    {
        $this->expectExceptionMessage('The configuration given to ComposableUnit has no `service`, so it is not the configuration of a composable unit. Pass the output of the console command ecotone:composable:config of the unit, as ComposableUnit::fromJson() of that JSON or ComposableUnit::fromArray() of the same structure.');

        ComposableUnit::fromJson('{"unitVersion": 1, "transport": "in-memory"}');
    }

    public function test_unit_configuration_whose_section_is_not_a_list_or_a_map_is_refused(): void
    {
        $this->expectExceptionMessage('The configuration given to ComposableUnit holds `commands` that is not a list or a map. Pass the output of the console command ecotone:composable:config of the unit, unchanged.');

        ComposableUnit::fromArray(['commands' => 'billing.charge'] + self::BILLING);
    }

    public function test_unit_configuration_with_a_subscription_missing_its_pattern_is_refused(): void
    {
        $this->expectExceptionMessage('The configuration given to ComposableUnit holds a subscription without `pattern` and `handler`. Pass the output of the console command ecotone:composable:config of the unit, unchanged.');

        ComposableUnit::fromArray(['subscriptions' => [['handler' => 'billing.charge']]] + self::BILLING);
    }

    public function test_application_refuses_a_unit_whose_handler_is_named_like_a_queue(): void
    {
        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. `name-collision`: `billing` is a handler of unit `billing` and a queue of unit `billing`. Correct the handlers of the unit or of this application named above');

        $this->application([], $this->channelsOf(['billing']), [ComposableUnit::fromArray(['handlers' => ['billing' => 'billing'], 'commands' => []] + self::BILLING)]);
    }

    public function test_application_refuses_a_unit_configuration_with_a_handler_name_that_is_not_a_name(): void
    {
        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. `invalid-name`: handler `billing charge` of unit `billing`. Correct the handlers of the unit or of this application named above');

        $this->application([], $this->channelsOf(['billing']), [ComposableUnit::fromArray(['handlers' => ['billing charge' => 'billing'], 'commands' => []] + self::BILLING)]);
    }

    #[DataProvider('unitConfigurationsTheApplicationRefuses')]
    public function test_application_refuses_a_unit_configuration_it_could_not_send_messages_by(string $problem, array $configuration): void
    {
        $handler = new class () {
            #[Asynchronous('shop_app')]
            #[InternalHandler('shop.store', endpointId: 'shop.store.endpoint')]
            public function store(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. ' . str_replace('{store}', $handler::class . '::store', $problem) . '. Correct the handlers of the unit or of this application named above, print the configuration of each changed unit again with its console command ecotone:composable:config, and pass the result to ComposableUnit::fromJson() or ComposableUnit::fromArray().');

        $this->application([$handler], $this->channelsOf(['billing', 'shop_app']), [ComposableUnit::fromArray($configuration + self::BILLING)]);
    }

    public static function unitConfigurationsTheApplicationRefuses(): iterable
    {
        yield 'a handler named like a handler of the application' => [
            '`handler-duplicate`: handler `shop.store` belongs to the application ({store}) and to unit `billing`',
            ['handlers' => ['shop.store' => 'billing'], 'commands' => []],
        ];
        yield 'a subscription pointing at a handler the unit does not list' => [
            '`handler-unknown`: subscription `order.*` of unit `billing` points at handler "billing.refund", which is not among its handlers',
            ['subscriptions' => [['pattern' => 'order.*', 'handler' => 'billing.refund']]],
        ];
        yield 'a queue that is not a name' => [
            '`invalid-name`: queue "billing queue" of handler `billing.charge` of unit `billing`',
            ['handlers' => ['billing.charge' => 'billing queue'], 'commands' => []],
        ];
        yield 'a wildcard in a command' => [
            '`invalid-name`: command `billing.*` of unit `billing`',
            ['commands' => ['billing.*' => 'billing.charge']],
        ];
    }

    public function test_application_refuses_a_unit_configuration_whose_command_points_at_a_handler_it_does_not_list(): void
    {
        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. `handler-unknown`: command `billing.refund` of unit `billing` points at handler "billing.refund", which is not among its handlers. Correct the handlers of the unit or of this application named above');

        $this->application([], $this->channelsOf(['billing']), [ComposableUnit::fromArray(['commands' => ['billing.refund' => 'billing.refund']] + self::BILLING)]);
    }

    public function test_application_refuses_a_unit_on_a_transport_it_has_no_queue_channel_on(): void
    {
        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. `transport-mismatch`: unit `billing` on transport `amqp`, and this application has queue channels on `in-memory`. Correct the handlers of the unit or of this application named above');

        $this->application([], $this->channelsOf(['billing']), [ComposableUnit::fromArray(['transport' => 'amqp'] + self::BILLING)]);
    }

    public function test_application_refuses_a_channel_for_the_queue_of_a_unit_that_is_not_on_the_transport_of_the_unit(): void
    {
        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. `transport-mismatch`: composable unit `billing` listens on queue `billing` over `in-memory`, and the message channel `billing` registered in this application is Ecotone\\Api\\ExtensionObject\\DynamicMessageChannelBuilder. Return the message channel builder composable unit `billing` registers for `billing` from a #[ServiceContext] method of this application instead.');

        $this->application(
            [],
            [DynamicMessageChannelBuilder::createRoundRobin('billing', ['shop_app']), SimpleMessageChannelBuilder::createQueueChannel('shop_app')],
            [ComposableUnit::fromArray(self::BILLING)],
        );
    }

    public function test_unit_configuration_names_the_transport_of_its_queues(): void
    {
        $billing = $this->unit('billing', [$this->chargingHandler()], $this->channelsOf(['billing']));

        $billing->runConsoleCommand('ecotone:composable:config', []);

        self::assertSame('in-memory', json_decode($billing->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR)['transport']);
    }

    private function applicationWithAnExportedAndTwoPrivateHandlers(): object
    {
        return new class () {
            private array $recorded = [];

            #[Orchestrator(inputChannelName: 'shop.storeThenAudit')]
            public function storeThenAudit(): array
            {
                return ['shop.store', 'shop.audit'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('shop.store', endpointId: 'shop.store.endpoint')]
            public function store(string $orderId): string
            {
                $this->recorded[] = "stored:{$orderId}";

                return $orderId;
            }

            #[InternalHandler('shop.audit')]
            public function audit(string $orderId): void
            {
                $this->recorded[] = "audited:{$orderId}";
            }

            #[CommandHandler('shop.secret', endpointId: 'shop.secret.endpoint')]
            public function secret(string $orderId): void
            {
                $this->recorded[] = "secret:{$orderId}";
            }

            #[QueryHandler('shop.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
    }

    private function appendingHandlers(): object
    {
        return new class () {
            private array $recorded = [];

            #[Asynchronous('billing')]
            #[InternalHandler('billing.append', endpointId: 'billing.append.endpoint')]
            public function append(string $payload): string
            {
                return $payload . '>append';
            }

            #[Asynchronous('billing')]
            #[InternalHandler('billing.record', endpointId: 'billing.record.endpoint')]
            public function record(string $payload): void
            {
                $this->recorded[] = $payload;
            }

            #[QueryHandler('billing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
    }

    private function chargingHandler(): object
    {
        return new class () {
            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
            }
        };
    }

    /**
     * @param list<object> $handlers
     * @param array<int|string, MessageChannelBuilder> $channels
     */
    private function unit(string $name, array $handlers, array $channels): FlowTestSupport
    {
        return EcotoneLite::composableUnitFlowTesting(
            $name,
            array_map(static fn (object $handler): string => $handler::class, $handlers),
            $handlers,
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), ...array_values($channels)],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    /**
     * @param list<object> $handlers
     * @param array<int|string, MessageChannelBuilder> $channels
     * @param list<ComposableUnit> $units
     */
    private function application(array $handlers, array $channels, array $units): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            array_map(static fn (object $handler): string => $handler::class, $handlers),
            $handlers,
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), ...array_values($channels), ...$units],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function configurationOf(FlowTestSupport $unit): ComposableUnit
    {
        $unit->runConsoleCommand('ecotone:composable:config', []);

        return ComposableUnit::fromJson($unit->getInMemoryConsoleWriter()->getWrittenContent());
    }

    /**
     * @param list<string> $names
     * @return array<string, MessageChannelBuilder>
     */
    private function channelsOf(array $names): array
    {
        $channels = [];
        foreach ($names as $name) {
            $channels[$name] = SimpleMessageChannelBuilder::createQueueChannel($name);
        }

        return $channels;
    }

    private function sendFromOutside(MessageChannelBuilder $queue, string $payload, array $headers): void
    {
        EcotoneLite::bootstrapFlowTesting(extensionObjects: [$queue], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)
            ->sendDirectToChannel($queue->getMessageChannelName(), $payload, $headers);
    }
}

interface Chargeable
{
}
