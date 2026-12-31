<?php

declare(strict_types=1);

namespace Test\Ecotone\Composable\Feature\Aggregates;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InitialState;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\Attribute\TargetIdentifier;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\AggregateNotFoundException;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class AggregatesTest extends TestCase
{
    public function test_state_stored_aggregate_of_a_unit_is_created_by_a_factory_command_sent_by_the_application(): void
    {
        [$shop, $orders] = $this->shopWithOrdersUnit();

        $shop->sendCommandWithRouting('orders.open', new OpenOrder('order-1'));
        $this->consume($orders, 'orders');

        self::assertSame('open', $orders->getAggregate($this->orderAggregate(), 'order-1')->status());
    }

    public function test_state_stored_aggregate_action_of_a_unit_resolves_the_identifier_from_the_command_property_sent_by_the_application(): void
    {
        [$shop, $orders] = $this->shopWithOrdersUnit();
        $shop->sendCommandWithRouting('orders.open', new OpenOrder('order-1'));

        $shop->sendCommandWithRouting('orders.cancel', new CancelOrder('order-1'));
        $this->consume($orders, 'orders');

        self::assertSame('cancelled', $orders->getAggregate($this->orderAggregate(), 'order-1')->status());
    }

    public function test_state_stored_aggregate_action_of_a_unit_resolves_the_identifier_from_aggregate_id_metadata_sent_by_the_application(): void
    {
        [$shop, $orders] = $this->shopWithOrdersUnit();
        $shop->sendCommandWithRouting('orders.open', new OpenOrder('order-1'));

        $shop->sendCommandWithRouting('orders.ship', metadata: ['aggregate.id' => 'order-1']);
        $this->consume($orders, 'orders');

        self::assertSame('shipped', $orders->getAggregate($this->orderAggregate(), 'order-1')->status());
    }

    public function test_state_stored_aggregate_action_of_a_unit_resolves_the_identifier_from_a_target_identifier_sent_by_the_application(): void
    {
        [$shop, $orders] = $this->shopWithOrdersUnit();
        $shop->sendCommandWithRouting('orders.open', new OpenOrder('order-1'));

        $shop->sendCommandWithRouting('orders.hold', new HoldOrder('order-1'));
        $this->consume($orders, 'orders');

        self::assertSame('held', $orders->getAggregate($this->orderAggregate(), 'order-1')->status());
    }

    public function test_state_stored_aggregate_action_of_a_unit_resolves_the_identifier_through_identifier_mapping_sent_by_the_application(): void
    {
        [$shop, $orders] = $this->shopWithOrdersUnit();
        $shop->sendCommandWithRouting('orders.open', new OpenOrder('order-1'));

        $shop->sendCommandWithRouting('orders.archive', new ArchiveOrder('order-1'));
        $this->consume($orders, 'orders');

        self::assertSame('archived', $orders->getAggregate($this->orderAggregate(), 'order-1')->status());
    }

    public function test_state_stored_aggregate_of_a_unit_with_several_identifiers_is_found_by_all_of_them_in_any_order(): void
    {
        $shelf = new #[Aggregate] #[Asynchronous('shelves')] class () {
            #[Identifier]
            private string $warehouseId;
            #[Identifier]
            private string $shelfId;
            private bool $isEmpty = false;

            #[CommandHandler('shelves.add', endpointId: 'shelves.add.endpoint')]
            public static function add(#[Header('warehouseId')] string $warehouseId, #[Header('shelfId')] string $shelfId): self
            {
                $shelf = new self();
                $shelf->warehouseId = $warehouseId;
                $shelf->shelfId = $shelfId;

                return $shelf;
            }

            #[CommandHandler('shelves.empty', endpointId: 'shelves.empty.endpoint')]
            public function empty(): void
            {
                $this->isEmpty = true;
            }

            public function isEmpty(): bool
            {
                return $this->isEmpty;
            }
        };
        $channels = $this->channelsOf(['shelves']);
        $shelves = $this->unit(name: 'shelves', handlers: [$shelf::class, $this->jsonConverter()], channels: $channels);
        $shop = $this->application(handlers: [$this->jsonConverter()], channels: $channels, units: [$this->configurationOf($shelves)]);

        $shop->sendCommandWithRouting('shelves.add', metadata: ['warehouseId' => 'w1', 'shelfId' => 's1']);
        $shop->sendCommandWithRouting('shelves.add', metadata: ['warehouseId' => 'w2', 'shelfId' => 's1']);
        $shop->sendCommandWithRouting('shelves.empty', metadata: ['aggregate.id' => ['shelfId' => 's1', 'warehouseId' => 'w1']]);
        $this->consume($shelves, 'shelves');

        self::assertTrue($shelves->getAggregate($shelf::class, ['warehouseId' => 'w1', 'shelfId' => 's1'])->isEmpty());
        self::assertFalse($shelves->getAggregate($shelf::class, ['warehouseId' => 'w2', 'shelfId' => 's1'])->isEmpty());
    }

    public function test_event_sourced_aggregate_of_a_unit_is_created_by_a_factory_command_sent_by_the_application(): void
    {
        [$shop, $tickets] = $this->shopWithTicketsUnit();

        $shop->sendCommandWithRouting('tickets.register', new RegisterTicket('ticket-1'));
        $this->consume($tickets, 'tickets');

        self::assertSame('registered', $tickets->getAggregate($this->ticketAggregate(), 'ticket-1')->status());
    }

    public function test_event_sourced_aggregate_action_of_a_unit_resolves_the_identifier_from_the_command_property_sent_by_the_application(): void
    {
        [$shop, $tickets] = $this->shopWithTicketsUnit();
        $shop->sendCommandWithRouting('tickets.register', new RegisterTicket('ticket-1'));

        $shop->sendCommandWithRouting('tickets.close', new CloseTicket('ticket-1'));
        $this->consume($tickets, 'tickets');

        self::assertSame('closed', $tickets->getAggregate($this->ticketAggregate(), 'ticket-1')->status());
    }

    public function test_event_sourced_aggregate_action_of_a_unit_resolves_the_identifier_from_aggregate_id_metadata_sent_by_the_application(): void
    {
        [$shop, $tickets] = $this->shopWithTicketsUnit();
        $shop->sendCommandWithRouting('tickets.register', new RegisterTicket('ticket-1'));

        $shop->sendCommandWithRouting('tickets.reopen', metadata: ['aggregate.id' => 'ticket-1']);
        $this->consume($tickets, 'tickets');

        self::assertSame('reopened', $tickets->getAggregate($this->ticketAggregate(), 'ticket-1')->status());
    }

    public function test_event_sourced_aggregate_action_of_a_unit_resolves_the_identifier_from_a_target_identifier_sent_by_the_application(): void
    {
        [$shop, $tickets] = $this->shopWithTicketsUnit();
        $shop->sendCommandWithRouting('tickets.register', new RegisterTicket('ticket-1'));

        $shop->sendCommandWithRouting('tickets.escalate', new EscalateTicket('ticket-1'));
        $this->consume($tickets, 'tickets');

        self::assertSame('escalated', $tickets->getAggregate($this->ticketAggregate(), 'ticket-1')->status());
    }

    public function test_event_sourced_aggregate_action_of_a_unit_resolves_the_identifier_through_identifier_mapping_sent_by_the_application(): void
    {
        [$shop, $tickets] = $this->shopWithTicketsUnit();
        $shop->sendCommandWithRouting('tickets.register', new RegisterTicket('ticket-1'));

        $shop->sendCommandWithRouting('tickets.assign', new AssignTicket('ticket-1'));
        $this->consume($tickets, 'tickets');

        self::assertSame('assigned', $tickets->getAggregate($this->ticketAggregate(), 'ticket-1')->status());
    }

    public function test_factory_and_action_of_a_unit_aggregate_sharing_a_routing_key_are_one_handler_the_application_creates_and_updates_through(): void
    {
        $channels = $this->channelsOf(['baskets']);
        $baskets = $this->unit('baskets', [$this->basketAggregate(), AddItem::class, $this->jsonConverter()], $channels);
        $baskets->runConsoleCommand('ecotone:composable:config', []);
        $configuration = $baskets->getInMemoryConsoleWriter()->getWrittenContent();
        $shop = $this->application([AddItem::class, $this->jsonConverter()], $channels, [ComposableUnit::fromJson($configuration)]);

        $shop->sendCommandWithRouting('basket.add', new AddItem('basket-1', 'apple'));
        $shop->sendCommandWithRouting('basket.add', new AddItem('basket-1', 'pear'));
        $this->consume($baskets, 'baskets');

        self::assertSame(['basket.add' => 'baskets'], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['handlers']);
        self::assertSame(['basket.add' => 'basket.add'], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['commands']);
        self::assertSame(['apple', 'pear'], $baskets->getAggregate($this->basketAggregate(), 'basket-1')->items());
    }

    public function test_aggregate_event_handlers_of_a_unit_react_to_events_of_the_application_using_identifier_mapping(): void
    {
        $channels = $this->channelsOf(['shipping']);
        $shipping = $this->unit('shipping', [$this->shipmentAggregate(), OrderWasOpened::class, OrderWasPaid::class, $this->jsonConverter()], $channels);
        $shop = $this->application(
            [$this->storefrontOrderAggregate(), OpenOrder::class, OrderWasOpened::class, OrderWasPaid::class, $this->jsonConverter()],
            $channels,
            [$this->configurationOf($shipping)],
        );

        $shop->sendCommandWithRouting('storefront.open', new OpenOrder('order-1'));
        $this->consume($shipping, 'shipping');
        self::assertSame('prepared', $shipping->getAggregate($this->shipmentAggregate(), 'order-1')->status());

        $shop->publishEvent(new OrderWasPaid('order-1'));
        $this->consume($shipping, 'shipping');

        self::assertSame('dispatched', $shipping->getAggregate($this->shipmentAggregate(), 'order-1')->status());
    }

    public function test_event_recorded_by_an_event_sourced_aggregate_of_the_application_reaches_the_event_handler_of_a_unit(): void
    {
        $support = new class () {
            private array $registered = [];

            #[Asynchronous('support')]
            #[EventHandler('ticket.was_registered', endpointId: 'support.whenTicketWasRegistered')]
            public function when(TicketWasRegistered $event): void
            {
                $this->registered[] = $event->ticketId;
            }

            #[QueryHandler('support.registered')]
            public function registered(): array
            {
                return $this->registered;
            }
        };
        $channels = $this->channelsOf(['support']);
        $supportUnit = $this->unit('support', [$support, TicketWasRegistered::class, $this->jsonConverter()], $channels);
        $shop = $this->application(
            [$this->deskTicketAggregate(), RegisterTicket::class, TicketWasRegistered::class, $this->jsonConverter()],
            $channels,
            [$this->configurationOf($supportUnit)],
        );

        $shop->sendCommandWithRouting('desk.register', new RegisterTicket('ticket-1'));
        self::assertSame([], $supportUnit->sendQueryWithRouting('support.registered'));

        $this->consume($supportUnit, 'support');

        self::assertSame(['ticket-1'], $supportUnit->sendQueryWithRouting('support.registered'));
    }

    public function test_event_recorded_by_an_aggregate_of_a_unit_reaches_the_handlers_of_the_unit_and_never_the_application(): void
    {
        $auditor = new class () {
            private array $opened = [];

            #[Asynchronous('orders')]
            #[EventHandler('order.was_opened', endpointId: 'orders.whenOrderWasOpened')]
            public function when(OrderWasOpened $event): void
            {
                $this->opened[] = $event->orderId;
            }

            #[QueryHandler('orders.opened')]
            public function opened(): array
            {
                return $this->opened;
            }
        };
        $storefront = new class () {
            private array $opened = [];

            #[Asynchronous('shop_app')]
            #[EventHandler('order.was_opened', endpointId: 'storefront.whenOrderWasOpened')]
            public function when(OrderWasOpened $event): void
            {
                $this->opened[] = $event->orderId;
            }

            #[QueryHandler('storefront.opened')]
            public function opened(): array
            {
                return $this->opened;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'orders']);
        $orders = $this->unit('orders', [$this->orderAggregate(), $auditor, ...$this->orderMessages(), $this->jsonConverter()], $channels);
        $shop = $this->application([$storefront, ...$this->orderMessages(), $this->jsonConverter()], $channels, [$this->configurationOf($orders)]);

        $shop->sendCommandWithRouting('orders.open', new OpenOrder('order-1'));
        $this->consume($orders, 'orders');
        $this->consume($shop, 'shop_app');
        $this->consume($orders, 'orders');
        $this->consume($shop, 'shop_app');

        self::assertSame(['order-1'], $orders->sendQueryWithRouting('orders.opened'));
        self::assertSame([], $shop->sendQueryWithRouting('storefront.opened'));
    }

    public function test_object_event_recorded_by_an_aggregate_of_the_application_reaches_a_unit_as_json(): void
    {
        $notifications = new class () {
            private array $received = [];

            #[Asynchronous('notifications')]
            #[EventHandler('order.was_paid', endpointId: 'notifications.whenOrderWasPaid')]
            public function when(string $body, #[Header(MessageHeaders::CONTENT_TYPE)] string $contentType): void
            {
                $this->received[] = [$body, $contentType];
            }

            #[QueryHandler('notifications.received')]
            public function received(): array
            {
                return $this->received;
            }
        };
        $channels = $this->channelsOf(['notifications']);
        $notificationsUnit = $this->unit('notifications', [$notifications], $channels);
        $shop = $this->application(
            [$this->storefrontOrderAggregate(), OpenOrder::class, OrderWasOpened::class, OrderWasPaid::class, $this->jsonConverter()],
            $channels,
            [$this->configurationOf($notificationsUnit)],
        );
        $shop->sendCommandWithRouting('storefront.open', new OpenOrder('order-1'));

        $shop->sendCommandWithRouting('storefront.pay', metadata: ['aggregate.id' => 'order-1']);
        $this->consume($notificationsUnit, 'notifications');

        self::assertSame([['{"orderId":"order-1"}', 'application/json']], $notificationsUnit->sendQueryWithRouting('notifications.received'));
    }

    public function test_output_channel_of_an_application_aggregate_factory_continues_in_a_unit_with_the_aggregate_identifier(): void
    {
        $channels = $this->channelsOf(['audit']);
        $audit = $this->unit('audit', [$this->audit()], $channels);
        $shop = $this->application([$this->invoiceAggregate(), IssueInvoice::class, PayInvoice::class, $this->jsonConverter()], $channels, [$this->configurationOf($audit)]);

        $shop->sendCommandWithRouting('invoices.issue', new IssueInvoice('invoice-1'));
        self::assertSame([], $audit->sendQueryWithRouting('audit.recorded'));

        $this->consume($audit, 'audit');

        self::assertSame(['invoice-1'], $audit->sendQueryWithRouting('audit.recorded'));
    }

    public function test_output_channel_of_an_application_aggregate_action_continues_in_a_unit_with_the_result(): void
    {
        $channels = $this->channelsOf(['audit']);
        $audit = $this->unit('audit', [$this->audit()], $channels);
        $shop = $this->application([$this->invoiceAggregate(), IssueInvoice::class, PayInvoice::class, $this->jsonConverter()], $channels, [$this->configurationOf($audit)]);
        $shop->sendCommandWithRouting('invoices.issue', new IssueInvoice('invoice-1'));

        $shop->sendCommandWithRouting('invoices.pay', new PayInvoice('invoice-1'));
        $this->consume($audit, 'audit');

        self::assertSame(['invoice-1', 'invoice-1:paid'], $audit->sendQueryWithRouting('audit.recorded'));
    }

    public function test_output_channel_of_a_unit_aggregate_factory_continues_in_a_handler_of_the_unit_with_the_aggregate_identifier(): void
    {
        [$shop, $billing] = $this->shopWithBillingUnit([]);

        $shop->sendCommandWithRouting('receipts.issue', new IssueReceipt('receipt-1'));
        $this->consume($billing, 'billing');

        self::assertSame(['receipt-1'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_output_channel_of_a_unit_aggregate_action_continues_in_a_handler_of_the_unit_with_the_result(): void
    {
        [$shop, $billing] = $this->shopWithBillingUnit([]);
        $shop->sendCommandWithRouting('receipts.issue', new IssueReceipt('receipt-1'));

        $shop->sendCommandWithRouting('receipts.print', new PrintReceipt('receipt-1'));
        $this->consume($billing, 'billing');

        self::assertSame(['receipt-1', 'receipt-1:printed'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_result_of_a_unit_aggregate_action_arrives_in_the_application_handler_that_follows_it(): void
    {
        $storefront = new class () {
            private array $recorded = [];

            #[CommandHandler('storefront.voidReceipt', outputChannelName: 'storefront.voiding')]
            public function void(string $receiptId): VoidReceipt
            {
                return new VoidReceipt($receiptId);
            }

            #[Orchestrator(inputChannelName: 'storefront.voiding')]
            public function voiding(): array
            {
                return ['receipts.void', 'storefront.recordVoided'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('storefront.recordVoided', endpointId: 'storefront.recordVoided.endpoint')]
            public function recordVoided(string $result): void
            {
                $this->recorded[] = $result;
            }

            #[QueryHandler('storefront.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        [$shop, $billing] = $this->shopWithBillingUnit([$storefront]);
        $shop->sendCommandWithRouting('receipts.issue', new IssueReceipt('receipt-1'));

        $shop->sendCommandWithRouting('storefront.voidReceipt', 'receipt-1');
        $this->consume($billing, 'billing');
        self::assertSame([], $shop->sendQueryWithRouting('storefront.recorded'));

        $this->consume($shop, 'shop_app');

        self::assertSame(['receipt-1:voided'], $shop->sendQueryWithRouting('storefront.recorded'));
    }

    public function test_command_sent_to_an_aggregate_of_a_unit_returns_nothing_to_the_application_and_is_handled_by_the_unit(): void
    {
        [$shop, $orders] = $this->shopWithOrdersUnit();

        $result = $shop->getCommandBus()->sendWithRouting('orders.open', new OpenOrder('order-1'));
        $this->consume($orders, 'orders');

        self::assertNull($result);
        self::assertSame('open', $orders->getAggregate($this->orderAggregate(), 'order-1')->status());
    }

    public function test_query_handler_on_an_aggregate_of_a_unit_is_answered_inside_the_unit_and_is_not_part_of_its_configuration(): void
    {
        $channels = $this->channelsOf(['orders']);
        $orders = $this->unit('orders', [$this->orderAggregate(), ...$this->orderMessages(), $this->jsonConverter()], $channels);
        $orders->runConsoleCommand('ecotone:composable:config', []);
        $configuration = json_decode($orders->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR);
        $shop = $this->application([...$this->orderMessages(), $this->jsonConverter()], $channels, [ComposableUnit::fromArray($configuration)]);
        $shop->sendCommandWithRouting('orders.open', new OpenOrder('order-1'));
        $this->consume($orders, 'orders');

        self::assertSame('open', $orders->sendQueryWithRouting('orders.status', metadata: ['aggregate.id' => 'order-1']));
        self::assertSame(
            ['orders.archive' => 'orders', 'orders.cancel' => 'orders', 'orders.hold' => 'orders', 'orders.open' => 'orders', 'orders.ship' => 'orders'],
            $configuration['handlers'],
        );
    }

    public function test_action_command_for_a_missing_aggregate_fails_the_consumer_of_the_unit_owning_it(): void
    {
        [$shop, $orders] = $this->shopWithOrdersUnit();
        $shop->sendCommandWithRouting('orders.cancel', new CancelOrder('order-missing'));

        $this->expectException(AggregateNotFoundException::class);

        $this->consume($orders, 'orders');
    }

    public function test_action_command_without_an_identifier_fails_the_consumer_of_the_unit_owning_it(): void
    {
        [$shop, $orders] = $this->shopWithOrdersUnit();
        $shop->sendCommandWithRouting('orders.open', new OpenOrder('order-1'));
        $shop->sendCommandWithRouting('orders.ship');

        $this->expectException(AggregateNotFoundException::class);

        $this->consume($orders, 'orders');
    }

    public function test_custom_headers_and_correlation_of_a_command_reach_the_unit_subscribing_to_the_event_the_application_aggregate_recorded(): void
    {
        $notifications = new class () {
            private array $received = [];

            #[Asynchronous('notifications')]
            #[EventHandler('order.was_opened', endpointId: 'notifications.whenOrderWasOpened')]
            public function when(OrderWasOpened $event, #[Headers] array $headers): void
            {
                $this->received[] = ['event' => $event, 'headers' => $headers];
            }

            #[QueryHandler('notifications.received')]
            public function received(): array
            {
                return $this->received;
            }
        };
        $channels = $this->channelsOf(['notifications']);
        $notificationsUnit = $this->unit('notifications', [$notifications, OrderWasOpened::class, $this->jsonConverter()], $channels);
        $shop = $this->application(
            [$this->storefrontOrderAggregate(), OpenOrder::class, OrderWasOpened::class, OrderWasPaid::class, $this->jsonConverter()],
            $channels,
            [$this->configurationOf($notificationsUnit)],
        );

        $shop->sendCommandWithRouting('storefront.open', new OpenOrder('order-1'), metadata: ['tenant' => 'acme']);
        $this->consume($notificationsUnit, 'notifications');

        [$received] = $notificationsUnit->sendQueryWithRouting('notifications.received');
        self::assertSame('acme', $received['headers']['tenant']);
        self::assertSame($received['event']->commandCorrelationId, $received['headers'][MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertSame($received['event']->commandId, $received['headers'][MessageHeaders::PARENT_MESSAGE_ID]);
    }

    public function test_custom_headers_and_correlation_of_a_command_of_the_application_reach_the_unit_handler_of_the_event_the_unit_aggregate_recorded(): void
    {
        $auditor = new class () {
            private array $received = [];

            #[Asynchronous('orders')]
            #[EventHandler('order.was_opened', endpointId: 'orders.whenOrderWasOpened')]
            public function when(OrderWasOpened $event, #[Headers] array $headers): void
            {
                $this->received[] = ['event' => $event, 'headers' => $headers];
            }

            #[QueryHandler('orders.received')]
            public function received(): array
            {
                return $this->received;
            }
        };
        $storefront = new class () {
            private array $sent = [];

            #[CommandHandler('storefront.checkout', outputChannelName: 'orders.open')]
            public function checkout(string $orderId, #[Header(MessageHeaders::MESSAGE_CORRELATION_ID)] string $correlationId): OpenOrder
            {
                $this->sent[] = $correlationId;

                return new OpenOrder($orderId);
            }

            #[QueryHandler('storefront.sent')]
            public function sent(): array
            {
                return $this->sent;
            }
        };
        $channels = $this->channelsOf(['orders']);
        $orders = $this->unit('orders', [$this->orderAggregate(), $auditor, ...$this->orderMessages(), $this->jsonConverter()], $channels);
        $shop = $this->application([$storefront, ...$this->orderMessages(), $this->jsonConverter()], $channels, [$this->configurationOf($orders)]);

        $shop->sendCommandWithRouting('storefront.checkout', 'order-1', metadata: ['tenant' => 'acme']);
        $this->consume($orders, 'orders');

        [$received] = $orders->sendQueryWithRouting('orders.received');
        self::assertSame('acme', $received['headers']['tenant']);
        self::assertSame($shop->sendQueryWithRouting('storefront.sent'), [$received['headers'][MessageHeaders::MESSAGE_CORRELATION_ID]]);
        self::assertSame($received['event']->commandCorrelationId, $received['headers'][MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertSame($received['event']->commandId, $received['headers'][MessageHeaders::PARENT_MESSAGE_ID]);
    }

    public function test_causal_chain_of_aggregate_events_of_the_application_answered_by_a_unit_runs_to_its_end(): void
    {
        $umpire = new class () {
            #[EventHandler('ball.was_hit', endpointId: 'umpire.whenBallWasHit', outputChannelName: 'umpire.returning')]
            public function whenBallWasHit(BallWasHit $event): ?BallWasHit
            {
                return $event->hits < 20 ? $event : null;
            }

            #[Orchestrator(inputChannelName: 'umpire.returning')]
            public function returning(): array
            {
                return ['opponent.return', 'rally.hit_back'];
            }
        };
        $opponent = new class () {
            #[Asynchronous('opponent')]
            #[CommandHandler('opponent.return', endpointId: 'opponent.return.endpoint')]
            public function return(BallWasHit $ball): HitBallBack
            {
                return new HitBallBack($ball->rallyId);
            }
        };
        $channels = $this->channelsOf(['shop_app', 'opponent']);
        $opponentUnit = $this->unit('opponent', [$opponent, BallWasHit::class, HitBallBack::class, $this->jsonConverter()], $channels);
        $shop = $this->application(
            [$this->rallyAggregate(), $umpire, BallWasHit::class, HitBallBack::class, $this->jsonConverter()],
            $channels,
            [$this->configurationOf($opponentUnit)],
        );

        $shop->sendCommandWithRouting('rally.serve', 'rally-1');
        for ($volley = 0; $volley < 20; $volley++) {
            $this->consume($opponentUnit, 'opponent');
            $this->consume($shop, 'shop_app');
        }

        self::assertSame(20, $shop->getAggregate($this->rallyAggregate(), 'rally-1')->hits());
    }

    private function audit(): object
    {
        return new class () {
            private array $recorded = [];

            #[Asynchronous('audit')]
            #[InternalHandler('audit.record', endpointId: 'audit.record.endpoint')]
            public function record(string $entry): void
            {
                $this->recorded[] = $entry;
            }

            #[QueryHandler('audit.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
    }

    /**
     * @return array{FlowTestSupport, FlowTestSupport}
     */
    private function shopWithOrdersUnit(): array
    {
        $channels = $this->channelsOf(['orders']);
        $orders = $this->unit('orders', [$this->orderAggregate(), ...$this->orderMessages(), $this->jsonConverter()], $channels);
        $shop = $this->application([...$this->orderMessages(), $this->jsonConverter()], $channels, [$this->configurationOf($orders)]);

        return [$shop, $orders];
    }

    /**
     * @return array{FlowTestSupport, FlowTestSupport}
     */
    private function shopWithTicketsUnit(): array
    {
        $channels = $this->channelsOf(['tickets']);
        $tickets = $this->unit('tickets', [$this->ticketAggregate(), ...$this->ticketMessages(), $this->jsonConverter()], $channels);
        $shop = $this->application([...$this->ticketMessages(), $this->jsonConverter()], $channels, [$this->configurationOf($tickets)]);

        return [$shop, $tickets];
    }

    /**
     * @param list<object> $applicationHandlers
     * @return array{FlowTestSupport, FlowTestSupport}
     */
    private function shopWithBillingUnit(array $applicationHandlers): array
    {
        $recorder = new class () {
            private array $recorded = [];

            #[Asynchronous('billing')]
            #[InternalHandler('billing.record', endpointId: 'billing.record.endpoint')]
            public function record(string $entry): void
            {
                $this->recorded[] = $entry;
            }

            #[QueryHandler('billing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $messages = [IssueReceipt::class, PrintReceipt::class, VoidReceipt::class];
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->receiptAggregate(), $recorder, ...$messages, $this->jsonConverter()], $channels);
        $shop = $this->application([...$applicationHandlers, ...$messages, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        return [$shop, $billing];
    }

    private function consume(FlowTestSupport $ecotone, string $channel): void
    {
        $ecotone->run($channel, ExecutionPollingMetadata::createWithFinishWhenNoMessages());
    }

    public function test_readonly_aggregate_of_a_unit_is_created_and_moved_to_its_next_state_by_commands_of_the_application(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [ReadonlyVoucher::class], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('voucher.issue', 'voucher-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->sendCommandWithRouting('voucher.use', 'voucher-1', metadata: ['aggregate.id' => 'voucher-1']);
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(1, $billing->getAggregate(ReadonlyVoucher::class, 'voucher-1')->uses);
    }

    public function test_flow_of_the_application_ends_in_the_unit_after_an_action_of_a_readonly_aggregate_which_returns_its_next_state_and_no_result(): void
    {
        $storefront = new class () {
            private array $recorded = [];

            #[CommandHandler('storefront.useVoucher', outputChannelName: 'storefront.usingVoucher')]
            public function useVoucher(string $voucherId): string
            {
                return $voucherId;
            }

            #[Orchestrator(inputChannelName: 'storefront.usingVoucher')]
            public function usingVoucher(): array
            {
                return ['voucher.use', 'storefront.record'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('storefront.record', endpointId: 'storefront.record.endpoint')]
            public function record(string $result): void
            {
                $this->recorded[] = $result;
            }

            #[QueryHandler('storefront.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [ReadonlyVoucher::class], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('voucher.issue', 'voucher-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->sendCommandWithRouting('storefront.useVoucher', 'voucher-1', metadata: ['aggregate.id' => 'voucher-1']);
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(1, $billing->getAggregate(ReadonlyVoucher::class, 'voucher-1')->uses);
        self::assertSame([], $shop->sendQueryWithRouting('storefront.recorded'));
    }

    public function test_readonly_saga_of_a_unit_is_started_and_moved_to_its_next_state_by_commands_of_the_application(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [ReadonlyRefund::class], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('refund.start', 'refund-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->sendCommandWithRouting('refund.approve', 'refund-1', metadata: ['aggregate.id' => 'refund-1']);
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(1, $billing->getSaga(ReadonlyRefund::class, 'refund-1')->approvals);
    }

    public function test_readonly_event_sourced_aggregate_of_a_unit_records_the_events_of_commands_of_the_application(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [ReadonlyLedger::class], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('ledger.open', 'ledger-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->sendCommandWithRouting('ledger.post', 'ledger-1', metadata: ['aggregate.id' => 'ledger-1']);
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(1, $billing->sendQueryWithRouting('ledger.postings', metadata: ['aggregate.id' => 'ledger-1']));
    }

    /**
     * @param array<int|string, object|string> $handlers
     * @param array<int|string, MessageChannelBuilder> $channels
     */
    private function unit(string $name, array $handlers, array $channels): FlowTestSupport
    {
        return EcotoneLite::composableUnitFlowTesting(
            $name,
            array_map(static fn (object|string $handler): string => is_object($handler) ? $handler::class : $handler, array_values($handlers)),
            array_values(array_filter($handlers, is_object(...))),
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                ...array_values($channels),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    /**
     * @param array<int|string, object|string> $handlers
     * @param array<int|string, MessageChannelBuilder> $channels
     * @param list<ComposableUnit> $units
     */
    private function application(array $handlers, array $channels, array $units): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            array_map(static fn (object|string $handler): string => is_object($handler) ? $handler::class : $handler, array_values($handlers)),
            array_values(array_filter($handlers, is_object(...))),
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                ...array_values($channels),
                ...$units,
            ],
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

    private function jsonConverter(): object
    {
        return new #[MediaTypeConverter] class () implements PayloadConverter {
            public function matches(Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType): bool
            {
                if ($targetType->isUnionType() || ($targetType->isClassOrInterface() && ! $targetType->isClassNotInterface())) {
                    return false;
                }

                return ($sourceMediaType->isCompatibleWith(MediaType::createApplicationJson()) && $targetMediaType->isCompatibleWith(MediaType::createApplicationXPHP()))
                    || ($sourceMediaType->isCompatibleWith(MediaType::createApplicationXPHP()) && $targetMediaType->isCompatibleWith(MediaType::createApplicationJson()));
            }

            public function convert($source, Type $sourceType, MediaType $sourceMediaType, Type $targetType, MediaType $targetMediaType)
            {
                if ($targetMediaType->isCompatibleWith(MediaType::createApplicationJson())) {
                    return json_encode(is_object($source) ? get_object_vars($source) : $source, JSON_THROW_ON_ERROR);
                }

                $data = json_decode($source, true, flags: JSON_THROW_ON_ERROR);
                $targetClass = $targetType->toString();

                return $targetType->isClassOrInterface() ? new $targetClass(...$data) : $data;
            }
        };
    }

    /**
     * @return list<class-string>
     */
    private function orderMessages(): array
    {
        return [OpenOrder::class, CancelOrder::class, HoldOrder::class, ArchiveOrder::class, OrderWasOpened::class];
    }

    /**
     * @return list<class-string>
     */
    private function ticketMessages(): array
    {
        return [RegisterTicket::class, CloseTicket::class, EscalateTicket::class, AssignTicket::class, TicketWasRegistered::class, TicketWasClosed::class, TicketWasReopened::class, TicketWasEscalated::class, TicketWasAssigned::class];
    }

    private function orderAggregate(): string
    {
        return (new #[Aggregate] #[Asynchronous('orders')] class () {
            use WithEvents;

            private string $status = 'open';

            #[Identifier]
            private string $orderId;

            #[CommandHandler('orders.open', endpointId: 'orders.open.endpoint')]
            public static function open(OpenOrder $command, #[Header(MessageHeaders::MESSAGE_ID)] string $commandId, #[Header(MessageHeaders::MESSAGE_CORRELATION_ID)] string $correlationId): self
            {
                $order = new self();
                $order->orderId = $command->orderId;
                $order->recordThat(new OrderWasOpened($command->orderId, $commandId, $correlationId));

                return $order;
            }

            #[CommandHandler('orders.cancel', endpointId: 'orders.cancel.endpoint')]
            public function cancel(CancelOrder $command): void
            {
                $this->status = 'cancelled';
            }

            #[CommandHandler('orders.ship', endpointId: 'orders.ship.endpoint')]
            public function ship(): void
            {
                $this->status = 'shipped';
            }

            #[CommandHandler('orders.hold', endpointId: 'orders.hold.endpoint')]
            public function hold(HoldOrder $command): void
            {
                $this->status = 'held';
            }

            #[CommandHandler('orders.archive', endpointId: 'orders.archive.endpoint', identifierMapping: ['orderId' => 'payload.number'])]
            public function archive(ArchiveOrder $command): void
            {
                $this->status = 'archived';
            }

            #[QueryHandler('orders.status')]
            public function status(): string
            {
                return $this->status;
            }
        })::class;
    }

    private function storefrontOrderAggregate(): string
    {
        return (new #[Aggregate] class () {
            use WithEvents;

            #[Identifier]
            private string $orderId;

            #[CommandHandler('storefront.open')]
            public static function open(OpenOrder $command, #[Header(MessageHeaders::MESSAGE_ID)] string $commandId, #[Header(MessageHeaders::MESSAGE_CORRELATION_ID)] string $correlationId): self
            {
                $order = new self();
                $order->orderId = $command->orderId;
                $order->recordThat(new OrderWasOpened($command->orderId, $commandId, $correlationId));

                return $order;
            }

            #[CommandHandler('storefront.pay')]
            public function pay(): void
            {
                $this->recordThat(new OrderWasPaid($this->orderId));
            }
        })::class;
    }

    private function ticketAggregate(): string
    {
        return (new #[EventSourcingAggregate] #[Asynchronous('tickets')] class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $ticketId;
            private string $status;

            #[CommandHandler('tickets.register', endpointId: 'tickets.register.endpoint')]
            public static function register(RegisterTicket $command): array
            {
                return [new TicketWasRegistered($command->ticketId)];
            }

            #[CommandHandler('tickets.close', endpointId: 'tickets.close.endpoint')]
            public function close(CloseTicket $command): array
            {
                return [new TicketWasClosed($this->ticketId)];
            }

            #[CommandHandler('tickets.reopen', endpointId: 'tickets.reopen.endpoint')]
            public function reopen(): array
            {
                return [new TicketWasReopened($this->ticketId)];
            }

            #[CommandHandler('tickets.escalate', endpointId: 'tickets.escalate.endpoint')]
            public function escalate(EscalateTicket $command): array
            {
                return [new TicketWasEscalated($this->ticketId)];
            }

            #[CommandHandler('tickets.assign', endpointId: 'tickets.assign.endpoint', identifierMapping: ['ticketId' => 'payload.number'])]
            public function assign(AssignTicket $command): array
            {
                return [new TicketWasAssigned($this->ticketId)];
            }

            #[Apply]
            public function applyRegistered(TicketWasRegistered $event): void
            {
                $this->ticketId = $event->ticketId;
                $this->status = 'registered';
            }

            #[Apply]
            public function applyClosed(TicketWasClosed $event): void
            {
                $this->status = 'closed';
            }

            #[Apply]
            public function applyReopened(TicketWasReopened $event): void
            {
                $this->status = 'reopened';
            }

            #[Apply]
            public function applyEscalated(TicketWasEscalated $event): void
            {
                $this->status = 'escalated';
            }

            #[Apply]
            public function applyAssigned(TicketWasAssigned $event): void
            {
                $this->status = 'assigned';
            }

            public function status(): string
            {
                return $this->status;
            }
        })::class;
    }

    private function deskTicketAggregate(): string
    {
        return (new #[EventSourcingAggregate] class () {
            use WithAggregateVersioning;

            #[Identifier]
            private string $ticketId;

            #[CommandHandler('desk.register')]
            public static function register(RegisterTicket $command): array
            {
                return [new TicketWasRegistered($command->ticketId)];
            }

            #[Apply]
            public function applyRegistered(TicketWasRegistered $event): void
            {
                $this->ticketId = $event->ticketId;
            }
        })::class;
    }

    private function basketAggregate(): string
    {
        return (new #[Aggregate] class () {
            private array $items = [];

            #[Identifier]
            private string $basketId;

            #[Asynchronous('baskets')]
            #[CommandHandler('basket.add', endpointId: 'basket.create.endpoint')]
            public static function create(AddItem $command): self
            {
                $basket = new self();
                $basket->basketId = $command->basketId;
                $basket->items[] = $command->item;

                return $basket;
            }

            #[CommandHandler('basket.add')]
            public function add(AddItem $command): void
            {
                $this->items[] = $command->item;
            }

            public function items(): array
            {
                return $this->items;
            }
        })::class;
    }

    private function shipmentAggregate(): string
    {
        return (new #[Aggregate] #[Asynchronous('shipping')] class () {
            private string $status = 'prepared';

            #[Identifier]
            private string $shipmentId;

            #[EventHandler('order.was_opened', endpointId: 'shipping.whenOrderWasOpened')]
            public static function prepare(OrderWasOpened $event): self
            {
                $created = new self();
                $created->shipmentId = $event->orderId;

                return $created;
            }

            #[EventHandler('order.was_paid', endpointId: 'shipping.whenOrderWasPaid', identifierMapping: ['shipmentId' => 'payload.orderId'])]
            public function dispatch(OrderWasPaid $event): void
            {
                $this->status = 'dispatched';
            }

            public function status(): string
            {
                return $this->status;
            }
        })::class;
    }

    private function invoiceAggregate(): string
    {
        return (new #[Aggregate] class () {
            #[Identifier]
            private string $invoiceId;

            #[CommandHandler('invoices.issue', outputChannelName: 'audit.record')]
            public static function issue(IssueInvoice $command): self
            {
                $created = new self();
                $created->invoiceId = $command->invoiceId;

                return $created;
            }

            #[CommandHandler('invoices.pay', outputChannelName: 'audit.record')]
            public function pay(PayInvoice $command): string
            {
                return "{$this->invoiceId}:paid";
            }
        })::class;
    }

    private function receiptAggregate(): string
    {
        return (new #[Aggregate] #[Asynchronous('billing')] class () {
            #[Identifier]
            private string $receiptId;

            #[CommandHandler('receipts.issue', endpointId: 'receipts.issue.endpoint', outputChannelName: 'billing.record')]
            public static function issue(IssueReceipt $command): self
            {
                $created = new self();
                $created->receiptId = $command->receiptId;

                return $created;
            }

            #[CommandHandler('receipts.print', endpointId: 'receipts.print.endpoint', outputChannelName: 'billing.record')]
            public function print(PrintReceipt $command): string
            {
                return "{$this->receiptId}:printed";
            }

            #[CommandHandler('receipts.void', endpointId: 'receipts.void.endpoint')]
            public function void(VoidReceipt $command): string
            {
                return "{$this->receiptId}:voided";
            }
        })::class;
    }

    private function rallyAggregate(): string
    {
        return (new #[Aggregate] class () {
            use WithEvents;

            private int $hits = 0;

            #[Identifier]
            private string $rallyId;

            #[CommandHandler('rally.serve')]
            public static function serve(string $rallyId): self
            {
                $rally = new self();
                $rally->rallyId = $rallyId;
                $rally->recordThat(new BallWasHit($rallyId, 0));

                return $rally;
            }

            #[Asynchronous('shop_app')]
            #[CommandHandler('rally.hit_back', endpointId: 'rally.hitBack.endpoint')]
            public function hitBack(HitBallBack $command): void
            {
                $this->hits++;
                $this->recordThat(new BallWasHit($this->rallyId, $this->hits));
            }

            public function hits(): int
            {
                return $this->hits;
            }
        })::class;
    }
}

final class OpenOrder
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class CancelOrder
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class HoldOrder
{
    public function __construct(#[TargetIdentifier('orderId')] public readonly string $reference)
    {
    }
}

final class ArchiveOrder
{
    public function __construct(public readonly string $number)
    {
    }
}

#[NamedEvent('order.was_opened')]
final class OrderWasOpened
{
    public function __construct(public readonly string $orderId, public readonly string $commandId, public readonly string $commandCorrelationId)
    {
    }
}

#[NamedEvent('order.was_paid')]
final class OrderWasPaid
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class RegisterTicket
{
    public function __construct(public readonly string $ticketId)
    {
    }
}

final class CloseTicket
{
    public function __construct(public readonly string $ticketId)
    {
    }
}

final class EscalateTicket
{
    public function __construct(#[TargetIdentifier('ticketId')] public readonly string $reference)
    {
    }
}

final class AssignTicket
{
    public function __construct(public readonly string $number)
    {
    }
}

#[NamedEvent('ticket.was_registered')]
final class TicketWasRegistered
{
    public function __construct(public readonly string $ticketId)
    {
    }
}

#[NamedEvent('ticket.was_closed')]
final class TicketWasClosed
{
    public function __construct(public readonly string $ticketId)
    {
    }
}

#[NamedEvent('ticket.was_reopened')]
final class TicketWasReopened
{
    public function __construct(public readonly string $ticketId)
    {
    }
}

#[NamedEvent('ticket.was_escalated')]
final class TicketWasEscalated
{
    public function __construct(public readonly string $ticketId)
    {
    }
}

#[NamedEvent('ticket.was_assigned')]
final class TicketWasAssigned
{
    public function __construct(public readonly string $ticketId)
    {
    }
}

final class AddItem
{
    public function __construct(public readonly string $basketId, public readonly string $item)
    {
    }
}

final class IssueInvoice
{
    public function __construct(public readonly string $invoiceId)
    {
    }
}

final class PayInvoice
{
    public function __construct(public readonly string $invoiceId)
    {
    }
}

final class IssueReceipt
{
    public function __construct(public readonly string $receiptId)
    {
    }
}

final class PrintReceipt
{
    public function __construct(public readonly string $receiptId)
    {
    }
}

final class VoidReceipt
{
    public function __construct(public readonly string $receiptId)
    {
    }
}

final class HitBallBack
{
    public function __construct(public readonly string $rallyId)
    {
    }
}

#[NamedEvent('ball.was_hit')]
final class BallWasHit
{
    public function __construct(public readonly string $rallyId, public readonly int $hits)
    {
    }
}

#[Aggregate]
final readonly class ReadonlyVoucher
{
    public function __construct(#[Identifier] public string $voucherId, public int $uses = 0)
    {
    }

    #[Asynchronous('billing')]
    #[CommandHandler('voucher.issue', endpointId: 'voucher.issue.endpoint')]
    public static function issue(string $voucherId): self
    {
        return new self($voucherId);
    }

    #[Asynchronous('billing')]
    #[CommandHandler('voucher.use', endpointId: 'voucher.use.endpoint')]
    public function use(): self
    {
        return new self($this->voucherId, $this->uses + 1);
    }
}

#[Saga]
final readonly class ReadonlyRefund
{
    public function __construct(#[Identifier] public string $refundId, public int $approvals = 0)
    {
    }

    #[Asynchronous('billing')]
    #[CommandHandler('refund.start', endpointId: 'refund.start.endpoint')]
    public static function start(string $refundId): self
    {
        return new self($refundId);
    }

    #[Asynchronous('billing')]
    #[CommandHandler('refund.approve', endpointId: 'refund.approve.endpoint')]
    public function approve(): self
    {
        return new self($this->refundId, $this->approvals + 1);
    }
}

#[EventSourcingAggregate]
final readonly class ReadonlyLedger
{
    public function __construct(#[Identifier] public string $ledgerId, public int $postings)
    {
    }

    #[InitialState]
    public static function initialState(): self
    {
        return new self('', 0);
    }

    #[Asynchronous('billing')]
    #[CommandHandler('ledger.open', endpointId: 'ledger.open.endpoint')]
    public static function open(string $ledgerId): array
    {
        return [new LedgerWasOpened($ledgerId)];
    }

    #[Asynchronous('billing')]
    #[CommandHandler('ledger.post', endpointId: 'ledger.post.endpoint')]
    public function post(): array
    {
        return [new LedgerWasPostedTo($this->ledgerId)];
    }

    #[QueryHandler('ledger.postings')]
    public function postings(): int
    {
        return $this->postings;
    }

    #[Apply]
    public static function opened(LedgerWasOpened $event, self $state): self
    {
        return new self($event->ledgerId, 0);
    }

    #[Apply]
    public static function postedTo(LedgerWasPostedTo $event, self $state): self
    {
        return new self($state->ledgerId, $state->postings + 1);
    }
}

final class LedgerWasOpened
{
    public function __construct(public readonly string $ledgerId)
    {
    }
}

final class LedgerWasPostedTo
{
    public function __construct(public readonly string $ledgerId)
    {
    }
}
