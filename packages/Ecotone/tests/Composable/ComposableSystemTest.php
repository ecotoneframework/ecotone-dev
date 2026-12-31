<?php

declare(strict_types=1);

namespace Test\Ecotone\Composable;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Gathered;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Splitter;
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
use Ecotone\Api\Messaging\GatheredParts;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ComposableSystemTest extends TestCase
{
    private const PRINTER = [
        'unitVersion' => 1,
        'service' => 'shop',
        'unit' => 'printer',
        'transport' => 'in-memory',
        'handlers' => ['ticket.print' => 'printer'],
        'commands' => ['ticket.print' => 'ticket.print'],
        'subscriptions' => [],
    ];

    public function test_command_sent_with_the_ordinary_command_bus_of_the_application_is_handled_by_the_unit_owning_it(): void
    {
        $storefront = new class () {
            #[CommandHandler('storefront.checkout')]
            public function checkout(string $orderId, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('orders.place', $orderId);
            }
        };
        $orderRegistry = new class () {
            private array $placed = [];

            #[Asynchronous('orders')]
            #[CommandHandler('orders.place', endpointId: 'orders.place.endpoint')]
            public function place(string $orderId): void
            {
                $this->placed[] = $orderId;
            }

            #[QueryHandler('orders.placed')]
            public function placed(): array
            {
                return $this->placed;
            }
        };
        $channels = $this->channelsOf(['orders']);
        $orders = $this->unit('orders', [$orderRegistry], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($orders)]);

        $shop->sendCommandWithRouting('storefront.checkout', 'order-1');
        self::assertSame([], $orders->sendQueryWithRouting('orders.placed'));

        $orders->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-1'], $orders->sendQueryWithRouting('orders.placed'));
    }

    public function test_event_recorded_by_an_aggregate_of_the_application_reaches_the_event_handlers_of_units(): void
    {
        $billingHandler = new class () {
            private array $charged = [];

            #[Asynchronous('billing')]
            #[EventHandler('order.was_placed', endpointId: 'billing.whenOrderWasPlaced')]
            public function charge(OrderWasPlaced $event): void
            {
                $this->charged[] = $event->orderId;
            }

            #[QueryHandler('billing.charged')]
            public function charged(): array
            {
                return $this->charged;
            }
        };
        $notificationsHandler = new class () {
            private array $notified = [];

            #[Asynchronous('notifications')]
            #[EventHandler('order.*', endpointId: 'notifications.whenOrderChanged')]
            public function notify(OrderWasPlaced $event): void
            {
                $this->notified[] = $event->orderId;
            }

            #[QueryHandler('notifications.notified')]
            public function notified(): array
            {
                return $this->notified;
            }
        };
        $channels = $this->channelsOf(['billing', 'notifications']);
        $billing = $this->unit('billing', [$billingHandler, OrderWasPlaced::class, $this->jsonConverter()], [$channels['billing']]);
        $notifications = $this->unit('notifications', [$notificationsHandler, OrderWasPlaced::class, $this->jsonConverter()], [$channels['notifications']]);
        $shop = $this->application(
            [$this->orderAggregate(), OrderWasPlaced::class, $this->jsonConverter()],
            $channels,
            [$this->configurationOf($billing), $this->configurationOf($notifications)],
        );

        $shop->sendCommandWithRouting('orders.open', 'order-7');
        self::assertSame([], $billing->sendQueryWithRouting('billing.charged'));

        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $notifications->run('notifications', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-7'], $billing->sendQueryWithRouting('billing.charged'));
        self::assertSame(['order-7'], $notifications->sendQueryWithRouting('notifications.notified'));
    }

    public function test_event_published_inside_a_unit_reaches_the_handlers_of_the_unit_and_never_the_application(): void
    {
        $billingHandler = new class () {
            private array $receipts = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('payment.was_charged', $orderId);
            }

            #[Asynchronous('billing')]
            #[EventHandler('payment.was_charged', endpointId: 'billing.whenPaymentWasCharged')]
            public function receipt(string $orderId): void
            {
                $this->receipts[] = $orderId;
            }

            #[QueryHandler('billing.receipts')]
            public function receipts(): array
            {
                return $this->receipts;
            }
        };
        $orders = new class () {
            private array $paid = [];

            #[Asynchronous('shop_app')]
            #[EventHandler('payment.was_charged', endpointId: 'orders.whenPaymentWasCharged')]
            public function markPaid(string $orderId): void
            {
                $this->paid[] = $orderId;
            }

            #[QueryHandler('orders.paid')]
            public function paid(): array
            {
                return $this->paid;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$billingHandler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-7');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-7'], $billing->sendQueryWithRouting('billing.receipts'));
        self::assertSame([], $shop->sendQueryWithRouting('orders.paid'));
    }

    public function test_orchestrator_of_the_application_sends_to_a_handler_of_a_unit_and_the_result_comes_back_to_the_application(): void
    {
        $ticketing = new class () {
            private array $stored = [];

            #[CommandHandler('ticket.request', outputChannelName: 'ticketing.print')]
            public function request(string $ticket): string
            {
                return $ticket;
            }

            #[Orchestrator(inputChannelName: 'ticketing.print')]
            public function print(): array
            {
                return ['printer.render', 'ticketing.storeTicket'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('ticketing.storeTicket', endpointId: 'ticketing.storeTicket.endpoint')]
            public function store(string $ticket): void
            {
                $this->stored[] = $ticket;
            }

            #[QueryHandler('ticketing.stored')]
            public function stored(): array
            {
                return $this->stored;
            }
        };
        $renderer = new class () {
            #[Asynchronous('printer')]
            #[InternalHandler('printer.render', endpointId: 'printer.render.endpoint')]
            public function render(string $ticket): string
            {
                return "printed:{$ticket}";
            }
        };
        $channels = $this->channelsOf(['shop_app', 'printer']);
        $printer = $this->unit('printer', [$renderer], $channels);
        $shop = $this->application([$ticketing], $channels, [$this->configurationOf($printer)]);

        $shop->sendCommandWithRouting('ticket.request', 'ticket-1');
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $shop->sendQueryWithRouting('ticketing.stored'));

        $printer->run('printer', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $shop->sendQueryWithRouting('ticketing.stored'));

        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['printed:ticket-1'], $shop->sendQueryWithRouting('ticketing.stored'));
    }

    public function test_output_channel_of_an_application_handler_continues_in_a_unit_and_the_flow_comes_back(): void
    {
        $pricing = new class () {
            private array $quoted = [];

            #[CommandHandler('pricing.request', outputChannelName: 'pricing.flow')]
            public function request(int $amount): int
            {
                return $amount;
            }

            #[Orchestrator(inputChannelName: 'pricing.flow')]
            public function flow(): array
            {
                return ['pricing.quote', 'pricing.quoted'];
            }

            #[InternalHandler('pricing.quote', outputChannelName: 'tax.add')]
            public function quote(int $amount): int
            {
                return $amount * 2;
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('pricing.quoted', endpointId: 'pricing.quoted.endpoint')]
            public function quoted(int $amount): void
            {
                $this->quoted[] = $amount;
            }

            #[QueryHandler('pricing.quotes')]
            public function quotes(): array
            {
                return $this->quoted;
            }
        };
        $taxHandler = new class () {
            #[Asynchronous('tax')]
            #[InternalHandler('tax.add', endpointId: 'tax.add.endpoint')]
            public function add(int $amount): int
            {
                return $amount + 23;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'tax']);
        $tax = $this->unit('tax', [$taxHandler], $channels);
        $shop = $this->application([$pricing], $channels, [$this->configurationOf($tax)]);

        $shop->sendCommandWithRouting('pricing.request', 100);
        $tax->run('tax', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $shop->sendQueryWithRouting('pricing.quotes'));

        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame([223], $shop->sendQueryWithRouting('pricing.quotes'));
    }

    public function test_flow_passes_through_two_units_and_comes_back_to_the_application(): void
    {
        $checkout = new class () {
            private array $totals = [];

            #[CommandHandler('checkout.price', outputChannelName: 'checkout.flow')]
            public function price(string $basket): string
            {
                return $basket;
            }

            #[Orchestrator(inputChannelName: 'checkout.flow')]
            public function flow(): array
            {
                return ['pricing.quote', 'tax.add', 'checkout.total'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('checkout.total', endpointId: 'checkout.total.endpoint')]
            public function total(string $basket): void
            {
                $this->totals[] = $basket;
            }

            #[QueryHandler('checkout.totals')]
            public function totals(): array
            {
                return $this->totals;
            }
        };
        $pricingHandler = new class () {
            #[Asynchronous('pricing')]
            #[InternalHandler('pricing.quote', endpointId: 'pricing.quote.endpoint')]
            public function quote(string $basket): string
            {
                return "{$basket}>priced";
            }
        };
        $taxHandler = new class () {
            #[Asynchronous('tax')]
            #[InternalHandler('tax.add', endpointId: 'tax.add.endpoint')]
            public function add(string $basket): string
            {
                return "{$basket}>taxed";
            }
        };
        $channels = $this->channelsOf(['shop_app', 'pricing', 'tax']);
        $pricing = $this->unit('pricing', [$pricingHandler], $channels);
        $tax = $this->unit('tax', [$taxHandler], [$channels['tax'], $channels['shop_app']]);
        $shop = $this->application([$checkout], $channels, [$this->configurationOf($pricing), $this->configurationOf($tax)]);

        $shop->sendCommandWithRouting('checkout.price', 'basket-1');
        $tax->run('tax', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $shop->sendQueryWithRouting('checkout.totals'));

        $pricing->run('pricing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $shop->sendQueryWithRouting('checkout.totals'));

        $tax->run('tax', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['basket-1>priced>taxed'], $shop->sendQueryWithRouting('checkout.totals'));
    }

    public function test_unit_splits_a_message_handles_the_parts_and_returns_the_gathered_result_to_the_application(): void
    {
        $fulfilment = new class () {
            private array $picked = [];

            #[CommandHandler('fulfilment.request', outputChannelName: 'fulfilment.flow')]
            public function request(string $items): string
            {
                return $items;
            }

            #[Orchestrator(inputChannelName: 'fulfilment.flow')]
            public function flow(): array
            {
                return ['warehouse.pick', 'fulfilment.picked'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('fulfilment.picked', endpointId: 'fulfilment.picked.endpoint')]
            public function picked(string $items): void
            {
                $this->picked[] = $items;
            }

            #[QueryHandler('fulfilment.allPicked')]
            public function allPicked(): array
            {
                return $this->picked;
            }
        };
        $warehouseHandler = new class () {
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pick', endpointId: 'warehouse.pick.endpoint', outputChannelName: 'warehouse.split')]
            public function pick(string $items): array
            {
                return explode(' ', $items);
            }

            #[Splitter('warehouse.split', endpointId: 'warehouse.split.endpoint', outputChannelName: 'warehouse.pickItem', gatherChannelName: 'warehouse.pack')]
            public function split(array $items): array
            {
                return $items;
            }

            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pickItem', endpointId: 'warehouse.pickItem.endpoint')]
            public function pickItem(string $item): string
            {
                return strtoupper($item);
            }

            #[Gathered]
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pack', endpointId: 'warehouse.pack.endpoint')]
            public function pack(GatheredParts $parts): string
            {
                return implode('+', $parts->results);
            }
        };
        $channels = $this->channelsOf(['shop_app', 'warehouse']);
        $warehouse = EcotoneLite::composableUnitFlowTesting(
            'warehouse',
            [$warehouseHandler::class],
            [$warehouseHandler],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), ...array_values($channels)],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00 UTC'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $shop = $this->application([$fulfilment], $channels, [$this->configurationOf($warehouse)]);

        $shop->sendCommandWithRouting('fulfilment.request', 'pen ink');
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['PEN+INK'], $shop->sendQueryWithRouting('fulfilment.allPicked'));
    }

    public function test_gathered_result_of_a_unit_reaches_the_application_without_the_header_the_unit_kept_the_way_back_in(): void
    {
        $fulfilment = $this->fulfilmentContinuingWith(['warehouse.pick', 'fulfilment.picked']);
        $channels = $this->channelsOf(['shop_app', 'warehouse']);
        $warehouse = $this->unit('warehouse', [$this->warehousePickingEveryItem()], $channels);
        $shop = $this->application([$fulfilment], $channels, [$this->configurationOf($warehouse)]);

        $shop->sendCommandWithRouting('fulfilment.request', 'pen ink');
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['PEN+INK'], array_values($shop->sendQueryWithRouting('fulfilment.allPicked')));
        self::assertSame([], array_values(array_filter(
            $shop->sendQueryWithRouting('fulfilment.receivedHeaderNames'),
            static fn (string $name): bool => str_starts_with($name, 'ecotone_composable_gathering')
        )));
    }

    public function test_part_returning_nothing_in_a_unit_is_gathered_as_missing_and_the_result_returns_to_the_application(): void
    {
        $fulfilment = $this->fulfilmentContinuingWith(['warehouse.pick', 'fulfilment.picked']);
        $warehouseHandler = new class () {
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pick', endpointId: 'warehouse.pick.endpoint', outputChannelName: 'warehouse.split')]
            public function pick(string $items): array
            {
                return explode(' ', $items);
            }

            #[Splitter('warehouse.split', endpointId: 'warehouse.split.endpoint', outputChannelName: 'warehouse.pickItem', gatherChannelName: 'warehouse.pack')]
            public function split(array $items): array
            {
                return $items;
            }

            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pickItem', endpointId: 'warehouse.pickItem.endpoint')]
            public function pickItem(string $item): ?string
            {
                return $item === 'ink' ? null : strtoupper($item);
            }

            #[Gathered]
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pack', endpointId: 'warehouse.pack.endpoint')]
            public function pack(GatheredParts $parts): string
            {
                return implode('+', array_map(static fn (?string $item): string => $item ?? 'nothing', $parts->results));
            }
        };
        $channels = $this->channelsOf(['shop_app', 'warehouse']);
        $warehouse = $this->unit('warehouse', [$warehouseHandler], $channels);
        $shop = $this->application([$fulfilment], $channels, [$this->configurationOf($warehouse)]);

        $shop->sendCommandWithRouting('fulfilment.request', 'pen ink cup');
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['PEN+nothing+CUP'], array_values($shop->sendQueryWithRouting('fulfilment.allPicked')));
    }

    public function test_two_messages_split_in_a_unit_at_the_same_time_return_to_the_application_as_two_gathered_results_each_with_its_own_correlation(): void
    {
        $fulfilment = $this->fulfilmentContinuingWith(['warehouse.pick', 'fulfilment.picked']);
        $warehouseHandler = new class () {
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pick', endpointId: 'warehouse.pick.endpoint', outputChannelName: 'warehouse.split')]
            public function pick(string $items): array
            {
                return explode(' ', $items);
            }

            #[Splitter('warehouse.split', endpointId: 'warehouse.split.endpoint', outputChannelName: 'warehouse.pickItem', gatherChannelName: 'warehouse.pack')]
            public function split(array $items): array
            {
                return $items;
            }

            #[Asynchronous('warehouse_items')]
            #[InternalHandler('warehouse.pickItem', endpointId: 'warehouse.pickItem.endpoint')]
            public function pickItem(string $item): string
            {
                return strtoupper($item);
            }

            #[Gathered]
            #[Asynchronous('warehouse_packing')]
            #[InternalHandler('warehouse.pack', endpointId: 'warehouse.pack.endpoint')]
            public function pack(GatheredParts $parts): string
            {
                return implode('+', $parts->results);
            }
        };
        $channels = $this->channelsOf(['shop_app', 'warehouse', 'warehouse_items', 'warehouse_packing']);
        $warehouse = $this->unit('warehouse', [$warehouseHandler], $channels);
        $shop = $this->application([$fulfilment], $channels, [$this->configurationOf($warehouse)]);
        $oneMessage = ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1);

        $shop->sendCommandWithRouting('fulfilment.request', 'pen ink', metadata: [MessageHeaders::MESSAGE_CORRELATION_ID => 'order-1']);
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $warehouse->run('warehouse_items', $oneMessage);
        $shop->sendCommandWithRouting('fulfilment.request', 'cup mug', metadata: [MessageHeaders::MESSAGE_CORRELATION_ID => 'order-2']);
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $warehouse->run('warehouse_packing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $warehouse->run('warehouse_items', $oneMessage);
        $warehouse->run('warehouse_items', $oneMessage);
        $warehouse->run('warehouse_packing', $oneMessage);
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame(['order-1' => 'PEN+INK'], $shop->sendQueryWithRouting('fulfilment.allPicked'));

        $warehouse->run('warehouse_packing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $warehouse->run('warehouse_items', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $warehouse->run('warehouse_packing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-1' => 'PEN+INK', 'order-2' => 'CUP+MUG'], $shop->sendQueryWithRouting('fulfilment.allPicked'));
    }

    public function test_gathered_result_of_a_unit_passes_the_output_handler_of_the_gathering_handler_before_it_returns_to_the_application(): void
    {
        $fulfilment = $this->fulfilmentContinuingWith(['warehouse.pick', 'fulfilment.picked']);
        $warehouseHandler = new class () {
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pick', endpointId: 'warehouse.pick.endpoint', outputChannelName: 'warehouse.split')]
            public function pick(string $items): array
            {
                return explode(' ', $items);
            }

            #[Splitter('warehouse.split', endpointId: 'warehouse.split.endpoint', outputChannelName: 'warehouse.pickItem', gatherChannelName: 'warehouse.pack')]
            public function split(array $items): array
            {
                return $items;
            }

            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pickItem', endpointId: 'warehouse.pickItem.endpoint')]
            public function pickItem(string $item): string
            {
                return strtoupper($item);
            }

            #[Gathered]
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pack', endpointId: 'warehouse.pack.endpoint', outputChannelName: 'warehouse.label')]
            public function pack(GatheredParts $parts): string
            {
                return implode('+', $parts->results);
            }

            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.label', endpointId: 'warehouse.label.endpoint')]
            public function label(string $parcel): string
            {
                return "parcel[{$parcel}]";
            }
        };
        $channels = $this->channelsOf(['shop_app', 'warehouse']);
        $warehouse = $this->unit('warehouse', [$warehouseHandler], $channels);
        $shop = $this->application([$fulfilment], $channels, [$this->configurationOf($warehouse)]);

        $shop->sendCommandWithRouting('fulfilment.request', 'pen ink');
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['parcel[PEN+INK]'], array_values($shop->sendQueryWithRouting('fulfilment.allPicked')));
    }

    public function test_gathered_result_of_a_unit_continues_in_another_unit_when_the_application_wrote_that_unit_next(): void
    {
        $fulfilment = $this->fulfilmentContinuingWith(['warehouse.pick', 'courier.book', 'fulfilment.picked']);
        $courierHandler = new class () {
            #[Asynchronous('courier')]
            #[InternalHandler('courier.book', endpointId: 'courier.book.endpoint')]
            public function book(string $parcel): string
            {
                return "{$parcel}>booked";
            }
        };
        $channels = $this->channelsOf(['shop_app', 'warehouse', 'courier']);
        $warehouse = $this->unit('warehouse', [$this->warehousePickingEveryItem()], [$channels['warehouse'], $channels['courier']]);
        $courier = $this->unit('courier', [$courierHandler], [$channels['courier'], $channels['shop_app']]);
        $shop = $this->application([$fulfilment], $channels, [$this->configurationOf($warehouse), $this->configurationOf($courier)]);

        $shop->sendCommandWithRouting('fulfilment.request', 'pen ink');
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $shop->sendQueryWithRouting('fulfilment.allPicked'));

        $courier->run('courier', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['PEN+INK>booked'], array_values($shop->sendQueryWithRouting('fulfilment.allPicked')));
    }

    public function test_unit_handler_that_splits_its_own_result_returns_the_gathered_result_to_the_application(): void
    {
        $fulfilment = $this->fulfilmentContinuingWith(['warehouse.pick', 'fulfilment.picked']);
        $warehouseHandler = new class () {
            #[Splitter(gatherChannelName: 'warehouse.pack')]
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pick', endpointId: 'warehouse.pick.endpoint', outputChannelName: 'warehouse.pickItem')]
            public function pick(string $items): array
            {
                return explode(' ', $items);
            }

            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pickItem', endpointId: 'warehouse.pickItem.endpoint')]
            public function pickItem(string $item): string
            {
                return strtoupper($item);
            }

            #[Gathered]
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pack', endpointId: 'warehouse.pack.endpoint')]
            public function pack(GatheredParts $parts): string
            {
                return implode('+', $parts->results);
            }
        };
        $channels = $this->channelsOf(['shop_app', 'warehouse']);
        $warehouse = $this->unit('warehouse', [$warehouseHandler], $channels);
        $shop = $this->application([$fulfilment], $channels, [$this->configurationOf($warehouse)]);

        $shop->sendCommandWithRouting('fulfilment.request', 'pen ink');
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['PEN+INK'], array_values($shop->sendQueryWithRouting('fulfilment.allPicked')));
    }

    public function test_part_split_and_gathered_again_inside_a_unit_stays_in_the_unit_and_only_the_outer_gathered_result_returns_to_the_application(): void
    {
        $fulfilment = $this->fulfilmentContinuingWith(['warehouse.pick', 'fulfilment.picked']);
        $warehouseHandler = new class () {
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pick', endpointId: 'warehouse.pick.endpoint', outputChannelName: 'warehouse.split')]
            public function pick(string $orders): array
            {
                return explode(' ', $orders);
            }

            #[Splitter('warehouse.split', endpointId: 'warehouse.split.endpoint', outputChannelName: 'warehouse.splitOrder', gatherChannelName: 'warehouse.pack')]
            public function split(array $orders): array
            {
                return $orders;
            }

            #[Splitter('warehouse.splitOrder', endpointId: 'warehouse.splitOrder.endpoint', outputChannelName: 'warehouse.pickItem', gatherChannelName: 'warehouse.packOrder')]
            public function splitOrder(string $order): array
            {
                return explode('-', $order);
            }

            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pickItem', endpointId: 'warehouse.pickItem.endpoint')]
            public function pickItem(string $item): string
            {
                return strtoupper($item);
            }

            #[Gathered]
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.packOrder', endpointId: 'warehouse.packOrder.endpoint')]
            public function packOrder(GatheredParts $parts): string
            {
                return '(' . implode('+', $parts->results) . ')';
            }

            #[Gathered]
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pack', endpointId: 'warehouse.pack.endpoint')]
            public function pack(GatheredParts $parts): string
            {
                return implode('&', $parts->results);
            }
        };
        $channels = $this->channelsOf(['shop_app', 'warehouse']);
        $warehouse = $this->unit('warehouse', [$warehouseHandler], $channels);
        $shop = $this->application([$fulfilment], $channels, [$this->configurationOf($warehouse)]);

        $shop->sendCommandWithRouting('fulfilment.request', 'pen-ink cup-mug');
        $warehouse->run('warehouse', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['(PEN+INK)&(CUP+MUG)'], array_values($shop->sendQueryWithRouting('fulfilment.allPicked')));
    }

    public function test_message_queued_for_a_handler_that_moved_to_another_unit_is_rejected_and_later_messages_follow_the_handler(): void
    {
        $sender = new class () {
            #[CommandHandler('orders.complete')]
            public function complete(string $orderId, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('invoice.issue', $orderId);
            }
        };
        $legacyWithHandler = new class () {
            #[Asynchronous('legacy')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(string $orderId): void
            {
            }

            #[Asynchronous('legacy')]
            #[CommandHandler('legacy.archive', endpointId: 'legacy.archive.endpoint')]
            public function archive(string $orderId): void
            {
            }
        };
        $legacyWithoutHandler = new class () {
            #[Asynchronous('legacy')]
            #[CommandHandler('legacy.archive', endpointId: 'legacy.archive.endpoint')]
            public function archive(string $orderId): void
            {
            }
        };
        $billingHandler = new class () {
            private array $issued = [];

            #[Asynchronous('billing')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(string $orderId): void
            {
                $this->issued[] = $orderId;
            }

            #[QueryHandler('billing.issued')]
            public function issued(): array
            {
                return $this->issued;
            }
        };
        $channels = $this->channelsOf(['legacy', 'billing']);
        $shopBefore = $this->application([$sender], $channels, [$this->configurationOf($this->unit('legacy', [$legacyWithHandler], [$channels['legacy']]))]);
        $shopBefore->sendCommandWithRouting('orders.complete', 'queued-for-legacy');

        $legacy = $this->unit('legacy', [$legacyWithoutHandler], [$channels['legacy']]);
        $billing = $this->unit('billing', [$billingHandler], [$channels['billing']]);
        $shopAfter = $this->application([$sender], $channels, [$this->configurationOf($legacy), $this->configurationOf($billing)]);
        $shopAfter->sendCommandWithRouting('orders.complete', 'sent-after-the-move');

        $rejection = null;
        try {
            $legacy->run('legacy', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertStringContainsString('Composable unit `legacy` rejected a message received on `legacy`: handler-not-exported. Its routing slip `invoice.issue` starts with `invoice.issue`, which is no handler reachable through `legacy`, so nothing was invoked.', (string) $rejection);
        self::assertSame(['sent-after-the-move'], $billing->sendQueryWithRouting('billing.issued'));
    }

    public function test_application_has_no_consumer_for_the_queue_of_a_unit(): void
    {
        $printingHandler = new class () {
            private array $printed = [];

            #[Asynchronous('printer')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $ticket): void
            {
                $this->printed[] = $ticket;
            }

            #[QueryHandler('printer.printed')]
            public function printed(): array
            {
                return $this->printed;
            }
        };
        $channels = $this->channelsOf(['printer']);
        $printer = $this->unit('printer', [$printingHandler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($printer)]);
        $shop->sendCommandWithRouting('ticket.print', 'ticket-1');

        $refusal = null;
        try {
            $shop->run('printer', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        } catch (Throwable $exception) {
            $refusal = $exception->getMessage();
        }
        $printer->run('printer', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame('Endpoint with id printer was not found', $refusal);
        self::assertSame(['ticket-1'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_unit_configuration_maps_every_command_event_and_internal_handler_to_its_queue_and_leaves_out_query_handlers(): void
    {
        $handler = new class () {
            #[Asynchronous('printer')]
            #[InternalHandler('printer.render', endpointId: 'printer.render.endpoint')]
            public function render(string $ticket): string
            {
                return $ticket;
            }

            #[Asynchronous('printer')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $ticket): void
            {
            }

            #[Asynchronous('printer_events')]
            #[EventHandler('order.*', endpointId: 'printer.whenOrderChanged')]
            public function whenOrderChanged(string $orderId): void
            {
            }

            #[QueryHandler('printer.status')]
            public function status(): string
            {
                return 'idle';
            }
        };
        $printer = $this->unit('printer', [$handler], $this->channelsOf(['printer', 'printer_events']));

        $printer->runConsoleCommand('ecotone:composable:config', []);

        self::assertSame(
            [
                'unitVersion' => 1,
                'service' => 'shop',
                'unit' => 'printer',
                'transport' => 'in-memory',
                'handlers' => [
                    'printer.render' => 'printer',
                    'printer.whenOrderChanged' => 'printer_events',
                    'ticket.print' => 'printer',
                ],
                'commands' => ['ticket.print' => 'ticket.print'],
                'subscriptions' => [['pattern' => 'order.*', 'handler' => 'printer.whenOrderChanged']],
            ],
            json_decode($printer->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame('idle', $printer->sendQueryWithRouting('printer.status'));
    }

    public function test_unit_without_commands_or_subscriptions_prints_them_as_an_empty_json_object_and_list_the_application_accepts(): void
    {
        $handler = new class () {
            private array $rendered = [];

            #[Asynchronous('printer')]
            #[InternalHandler('printer.render', endpointId: 'printer.render.endpoint')]
            public function render(string $ticket): void
            {
                $this->rendered[] = $ticket;
            }

            #[QueryHandler('printer.rendered')]
            public function rendered(): array
            {
                return $this->rendered;
            }
        };
        $ticketing = new class () {
            #[CommandHandler('ticket.request', outputChannelName: 'printer.render')]
            public function request(string $ticket): string
            {
                return $ticket;
            }
        };
        $channels = $this->channelsOf(['printer']);
        $printer = $this->unit('printer', [$handler], $channels);
        $printer->runConsoleCommand('ecotone:composable:config', []);
        $configuration = $printer->getInMemoryConsoleWriter()->getWrittenContent();

        $shop = $this->application([$ticketing], $channels, [ComposableUnit::fromJson($configuration)]);
        $shop->sendCommandWithRouting('ticket.request', 'ticket-1');
        $printer->run('printer', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertStringContainsString('"commands": {}', $configuration);
        self::assertStringContainsString('"subscriptions": []', $configuration);
        self::assertSame(['ticket-1'], $printer->sendQueryWithRouting('printer.rendered'));
    }

    public function test_application_refuses_a_command_handled_by_two_units(): void
    {
        $billingHandler = new class () {
            #[Asynchronous('billing')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(string $orderId): void
            {
            }
        };
        $legacyHandler = new class () {
            #[Asynchronous('legacy')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(string $orderId): void
            {
            }
        };
        $channels = $this->channelsOf(['billing', 'legacy']);
        $billing = $this->configurationOf($this->unit('billing', [$billingHandler], [$channels['billing']]));
        $legacy = $this->configurationOf($this->unit('legacy', [$legacyHandler], [$channels['legacy']]));

        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. `handler-duplicate`: handler `invoice.issue` belongs to unit `billing` and to unit `legacy`. `command-duplicate`: command `invoice.issue` is handled by unit `billing` and by unit `legacy`. Correct the handlers of the unit or of this application named above, print the configuration of each changed unit again with its console command ecotone:composable:config, and pass the result to ComposableUnit::fromJson() or ComposableUnit::fromArray().');

        $this->application([], $channels, [$billing, $legacy]);
    }

    public function test_application_refuses_a_command_it_handles_itself_when_a_unit_handles_it_too(): void
    {
        $handler = new class () {
            #[CommandHandler('ticket.print')]
            public function print(string $ticket): void
            {
            }
        };

        $this->expectExceptionMessage("The composable units cannot be registered in service `shop`. `command-duplicate`: command `ticket.print` has a #[CommandHandler] in this application and is handled by `ticket.print` of unit `printer`. A command is handled by exactly one handler in the whole service. Remove the #[CommandHandler] here, or remove it from unit `printer`, print that unit's configuration again with its console command ecotone:composable:config and pass the result to ComposableUnit.");

        $this->application([$handler], $this->channelsOf(['printer']), [ComposableUnit::fromArray(self::PRINTER)]);
    }

    public function test_application_refuses_two_units_consuming_the_same_queue(): void
    {
        $shipping = ['unit' => 'shipping', 'handlers' => ['parcel.ship' => 'printer'], 'commands' => ['parcel.ship' => 'parcel.ship']] + self::PRINTER;

        $this->expectExceptionMessage('`queue-duplicate`: queue `printer` is consumed by unit `printer` and by unit `shipping`. Correct the handlers of the unit or of this application named above');

        $this->application([], $this->channelsOf(['printer']), [ComposableUnit::fromArray(self::PRINTER), ComposableUnit::fromArray($shipping)]);
    }

    public function test_application_handler_asynchronous_on_the_queue_of_a_unit_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('printer')]
            #[EventHandler('order.was_placed', endpointId: 'whenOrderWasPlaced')]
            public function when(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('`queue-duplicate`: queue `printer` is consumed by the application (' . $handler::class . '::when) and by unit `printer`. Correct the handlers of the unit or of this application named above');

        $this->application([$handler], $this->channelsOf(['printer']), [ComposableUnit::fromArray(self::PRINTER)]);
    }

    public function test_application_refuses_a_unit_of_another_service(): void
    {
        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. `service-mismatch`: unit `printer` is a participant of service "warehouse", and this application is service `shop`. Correct the handlers of the unit or of this application named above');

        $this->application([], $this->channelsOf(['printer']), [ComposableUnit::fromArray(['service' => 'warehouse'] + self::PRINTER)]);
    }

    public function test_application_refuses_the_same_unit_registered_twice(): void
    {
        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. `unit-duplicate`: unit `printer` is registered twice. Correct the handlers of the unit or of this application named above');

        $this->application([], $this->channelsOf(['printer']), [ComposableUnit::fromArray(self::PRINTER), ComposableUnit::fromArray(self::PRINTER)]);
    }

    public function test_application_refuses_a_unit_configuration_of_an_unknown_version(): void
    {
        $this->expectExceptionMessage('The composable units cannot be registered in service `shop`. `unsupported-unit-version`: unit `printer` declares unitVersion 2, only 1 is supported. Correct the handlers of the unit or of this application named above');

        $this->application([], $this->channelsOf(['printer']), [ComposableUnit::fromArray(['unitVersion' => 2] + self::PRINTER)]);
    }

    public function test_application_tested_alone_reaches_the_queue_of_an_in_memory_unit_without_registering_a_channel_for_it(): void
    {
        $shop = $this->applicationTestedAlone(ComposableUnit::fromArray(self::PRINTER));

        $shop->sendCommandWithRouting('ticket.print', 'order-1');
        $sent = $shop->popRecordedMessagesFrom('printer');

        self::assertCount(1, $sent);
        self::assertSame('order-1', $sent[0]->getPayload());
        self::assertSame('ticket.print', $sent[0]->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
    }

    public function test_unit_configuration_printed_for_rabbitmq_is_used_unchanged_over_in_memory_queues(): void
    {
        $shop = $this->applicationTestedAlone(ComposableUnit::fromJson(json_encode(['transport' => 'amqp'] + self::PRINTER))->withInMemoryTransport());

        $shop->sendCommandWithRouting('ticket.print', 'order-1');

        self::assertCount(1, $shop->popRecordedMessagesFrom('printer'));
    }

    public function test_application_with_composable_units_is_refused_without_an_enterprise_licence(): void
    {
        $this->expectExceptionMessage('ComposableUnit requires an Ecotone Enterprise licence. Without one, remove the #[ServiceContext] method returning ComposableUnit.');

        EcotoneLite::bootstrapFlowTesting(
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), SimpleMessageChannelBuilder::createQueueChannel('printer'), ComposableUnit::fromArray(self::PRINTER)],
            enabledModules: [],
        );
    }

    public function test_composable_unit_is_refused_without_an_enterprise_licence(): void
    {
        $handler = $this->printingHandler();

        $this->expectExceptionMessage('EcotoneLite::composableUnit() requires an Ecotone Enterprise licence. Without one, boot the application with EcotoneLite::bootstrap(): its handlers stay reachable inside it.');

        EcotoneLite::composableUnitFlowTesting(
            'printer',
            [$handler::class],
            [$handler],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), SimpleMessageChannelBuilder::createQueueChannel('printer')],
            enabledModules: [],
        );
    }

    public function test_application_with_composable_units_refuses_the_default_service_name(): void
    {
        $this->expectExceptionMessage("The service name `ecotoneService` cannot name a service built from composable units: the service application and every unit carry the same name, and it is how they tell they belong together. Set it in each of them with ServiceConfiguration::createWithDefaults()->withServiceName('ticketing'), using letters, digits, `_`, `.`, `:` and `-`.");

        EcotoneLite::bootstrapFlowTesting(
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('printer'), ComposableUnit::fromArray(self::PRINTER)],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_composable_unit_refuses_the_default_service_name(): void
    {
        $handler = $this->printingHandler();

        $this->expectExceptionMessage("The service name `ecotoneService` cannot name a service built from composable units: the service application and every unit carry the same name, and it is how they tell they belong together. Set it in each of them with ServiceConfiguration::createWithDefaults()->withServiceName('ticketing'), using letters, digits, `_`, `.`, `:` and `-`.");

        EcotoneLite::composableUnitFlowTesting(
            'printer',
            [$handler::class],
            [$handler],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('printer')],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_composable_unit_refuses_a_service_name_that_is_not_a_name(): void
    {
        $this->expectExceptionMessage('The service name `ticket shop` cannot name a service built from composable units');

        $this->unit('printer', [$this->printingHandler()], $this->channelsOf(['printer']), serviceName: 'ticket shop');
    }

    public function test_composable_unit_refuses_a_unit_name_that_is_not_a_name(): void
    {
        $this->expectExceptionMessage("EcotoneLite::composableUnit() was given the unit name `ticket printer`, which cannot name a unit: it is the name the service application knows this unit by. Use letters, digits, `_`, `.`, `:` and `-`, as in EcotoneLite::composableUnit('printer', ...).");

        $this->unit('ticket printer', [$this->printingHandler()], $this->channelsOf(['printer']));
    }

    public function test_unit_handler_that_is_not_asynchronous_is_refused(): void
    {
        $handler = new class () {
            #[CommandHandler('ticket.print')]
            public function print(string $ticket): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . "::print (`ticket.print`) of composable unit `printer` is not asynchronous, and a unit is reached through queues only: the service application could never run it. Add #[Asynchronous('printer')] to it and register that queue channel, for example AmqpBackedMessageChannelBuilder::create('printer'). Code that only this unit calls belongs in a plain method or a #[QueryHandler], which stay in process.");

        $this->unit('printer', [$handler], $this->channelsOf(['printer']));
    }

    public function test_unit_handler_asynchronous_on_two_queues_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous(['printer', 'printer_backup'])]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $ticket): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . "::print (`ticket.print`) of composable unit `printer` is #[Asynchronous] on printer, printer_backup, and a handler of a unit sits on exactly one queue, the one the service application sends its messages to. Name one queue channel, as in #[Asynchronous('printer')].");

        $this->unit('printer', [$handler], $this->channelsOf(['printer', 'printer_backup']));
    }

    public function test_unit_handler_on_a_queue_channel_that_is_not_registered_is_refused(): void
    {
        $handler = $this->printingHandler();

        $this->expectExceptionMessage('Handler ' . $handler::class . "::print (`ticket.print`) of composable unit `printer` is #[Asynchronous] on `printer`, and no queue channel of that name is registered. Register it, for example AmqpBackedMessageChannelBuilder::create('printer'), or SimpleMessageChannelBuilder::createQueueChannel('printer') in tests.");

        EcotoneLite::composableUnit(
            'printer',
            [$handler::class],
            [$handler],
            [ServiceConfiguration::createWithDefaults()->withServiceName('shop')],
            [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_unit_handler_on_a_channel_separate_applications_cannot_share_is_refused(): void
    {
        $handler = $this->printingHandler();

        $this->expectExceptionMessage('Handler ' . $handler::class . "::print (`ticket.print`) of composable unit `printer` is #[Asynchronous] on `printer`, registered with Ecotone\\Api\\ExtensionObject\\DynamicMessageChannelBuilder, which is not a queue channel separate applications can share: the participants of a service meet on a message broker or a database each of them connects to, so the service application has no queue to send to. Register it as a queue channel of the transport the service is on, for example AmqpBackedMessageChannelBuilder::create('printer'), or SimpleMessageChannelBuilder::createQueueChannel('printer') in tests.");

        $this->unit('printer', [$handler], [DynamicMessageChannelBuilder::createRoundRobin('printer', ['printer_one']), SimpleMessageChannelBuilder::createQueueChannel('printer_one')]);
    }

    public function test_unit_without_a_command_event_or_internal_handler_is_refused(): void
    {
        $handler = new class () {
            #[QueryHandler('printer.status')]
            public function status(): string
            {
                return 'idle';
            }
        };

        $this->expectExceptionMessage('Composable unit `printer` has no handler, so the service application has nothing to send it. Add a #[CommandHandler], #[EventHandler] or #[InternalHandler] with #[Asynchronous] to the classes passed to EcotoneLite::composableUnit().');

        $this->unit('printer', [$handler], $this->channelsOf(['printer']));
    }

    public function test_unit_given_the_configuration_of_a_unit_is_refused(): void
    {
        $this->expectExceptionMessage("Composable unit `printer` was given the configuration of a composable unit (ComposableUnit), and a unit holds none: it handles what it is sent and passes the result along the routing slip the service application wrote. Remove the ComposableUnit from this unit and register it in the service application instead. To pass a result on to another participant of the service, register a message channel for its queue here, for example AmqpBackedMessageChannelBuilder::create('ticketing_app').");

        $this->unit(
            'printer',
            [$this->printingHandler()],
            $this->channelsOf(['printer', 'shipping']),
            [ComposableUnit::fromArray(['unit' => 'shipping', 'handlers' => ['parcel.ship' => 'shipping'], 'commands' => ['parcel.ship' => 'parcel.ship']] + self::PRINTER)],
        );
    }

    public function test_unit_output_channel_naming_the_queue_of_another_participant_of_the_service_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('printer')]
            #[InternalHandler('printer.render', endpointId: 'printer.render.endpoint', outputChannelName: 'shop_app')]
            public function render(string $ticket): string
            {
                return $ticket;
            }
        };

        $this->expectExceptionMessage('Composable unit `printer` sends to `shop_app` from an outputChannelName, a gateway or a scheduled method, and `shop_app` is the queue of another participant of the service. A unit starts nothing outside itself: it returns a result, which follows the routing slip the service application wrote. Remove the output channel and return the result from the handler; in the service application, continue with it in an #[Orchestrator] returning the handler of this unit followed by a handler of the application.');

        $this->unit('printer', [$handler], $this->channelsOf(['printer', 'shop_app']));
    }

    public function test_unit_output_channel_naming_a_handler_of_another_participant_of_the_service_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('printer')]
            #[InternalHandler('printer.render', endpointId: 'printer.render.endpoint', outputChannelName: 'ticketing.storeTicket')]
            public function render(string $ticket): string
            {
                return $ticket;
            }
        };

        $this->expectExceptionMessage($handler::class . "::render of composable unit `printer` sends to `ticketing.storeTicket`, and this unit has no handler and no message channel of that name, so the message would be lost. When `ticketing.storeTicket` is a handler of the service application or of another unit: a unit starts nothing outside itself, it returns a result, which follows the routing slip the service application wrote. Remove the output channel and return the result from the handler; in the service application, continue with it in an #[Orchestrator] returning the handler of this unit followed by `ticketing.storeTicket`. To send a command to the service application from here, expose its handler there with ExposedCommandHandler and pass the printed output to ApplicationCommands in this unit. When `ticketing.storeTicket` is a step of this unit, add the handler to the classes passed to EcotoneLite::composableUnit(), for example #[Asynchronous('printer')] #[InternalHandler('ticketing.storeTicket')].");

        $this->unit('printer', [$handler], $this->channelsOf(['printer', 'shop_app']));
    }

    public function test_unit_event_handler_output_channel_naming_a_handler_of_another_participant_of_the_service_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('fulfilment')]
            #[EventHandler('order.was_placed', endpointId: 'fulfilment.whenOrderWasPlaced', outputChannelName: 'shop.markShipped')]
            public function ship(string $orderId): string
            {
                return $orderId;
            }
        };

        $this->expectExceptionMessage($handler::class . '::ship of composable unit `fulfilment` sends to `shop.markShipped`, and this unit has no handler and no message channel of that name, so the message would be lost.');

        $this->unit('fulfilment', [$handler], $this->channelsOf(['fulfilment']));
    }

    public function test_unit_output_channel_naming_another_handler_of_the_unit_continues_inside_the_unit(): void
    {
        $handler = new class () {
            private array $printed = [];

            #[Asynchronous('printer')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint', outputChannelName: 'printer.render')]
            public function print(string $ticket): string
            {
                return "ticket:{$ticket}";
            }

            #[Asynchronous('printer')]
            #[InternalHandler('printer.render', endpointId: 'printer.render.endpoint')]
            public function render(string $ticket): void
            {
                $this->printed[] = $ticket;
            }

            #[QueryHandler('printer.printed')]
            public function printed(): array
            {
                return $this->printed;
            }
        };
        $channels = $this->channelsOf(['printer']);
        $printer = $this->unit('printer', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($printer)]);

        $shop->sendCommandWithRouting('ticket.print', '7');
        $printer->run('printer', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['ticket:7'], $printer->sendQueryWithRouting('printer.printed'));
    }

    public function test_unit_handler_named_like_a_queue_channel_of_the_unit_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('printer')]
            #[InternalHandler('shop_app', endpointId: 'printer.render.endpoint')]
            public function render(string $ticket): string
            {
                return $ticket;
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . "::render of composable unit `printer` has the name `shop_app`, and `shop_app` is also a queue channel registered in this unit. A routing slip is a list of names, so a name is either a handler or a queue, never both. Rename the handler's routing key, endpointId or inputChannelName, or the queue channel.");

        $this->unit('printer', [$handler], $this->channelsOf(['printer', 'shop_app']));
    }

    public function test_unit_command_handler_without_a_routing_key_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('printer')]
            #[CommandHandler(endpointId: 'printer.issue.endpoint')]
            public function issue(OrderWasPlaced $command): void
            {
            }
        };

        $this->expectExceptionMessage('Command handler ' . $handler::class . "::issue of composable unit `printer` has no routing key, so the service application has no name to send its command by: a class name does not exist in another application. Give it one, as in #[CommandHandler('ticket.print')].");

        $this->unit('printer', [$handler], $this->channelsOf(['printer']));
    }

    public function test_unit_event_handler_without_an_endpoint_id_is_refused(): void
    {
        $handler = new class () {
            #[EventHandler('order.was_placed')]
            public function when(OrderWasPlaced $event): void
            {
            }
        };

        $this->expectExceptionMessage('Event handler ' . $handler::class . "::when of composable unit `printer` needs the event name it listens to and an endpointId, which becomes the name the service application delivers the event to: a class name does not exist in another application. Declare both, as in #[EventHandler('order.was_placed', endpointId: 'printer.whenOrderWasPlaced')], or type the first parameter with an event class carrying #[NamedEvent] and declare the endpointId.");

        $this->unit('printer', [$handler], $this->channelsOf(['printer']));
    }

    public function test_unit_event_handler_without_the_name_of_the_event_it_listens_to_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('printer')]
            #[EventHandler(endpointId: 'printer.whenTicketWasRequested')]
            public function when(TicketWasRequested $event): void
            {
            }
        };

        $this->expectExceptionMessage('Event handler ' . $handler::class . "::when of composable unit `printer` needs the event name it listens to and an endpointId, which becomes the name the service application delivers the event to: a class name does not exist in another application. Declare both, as in #[EventHandler('order.was_placed', endpointId: 'printer.whenOrderWasPlaced')], or type the first parameter with an event class carrying #[NamedEvent] and declare the endpointId.");

        $this->unit('printer', [$handler], $this->channelsOf(['printer']));
    }

    public function test_gateway_of_the_application_expecting_a_reply_from_a_handler_of_a_unit_is_refused(): void
    {
        $this->expectExceptionMessage('Gateway method ' . TicketPrinter::class . '::print sends to `ticket.print`, a handler of composable unit `printer`, and it declares a return value. Communication between the participants of a service is asynchronous, so the caller never receives a reply. Declare the method as void, or as nullable to always receive null, or continue with the result in a handler of this application: an #[Orchestrator] returning `ticket.print` followed by that handler.');

        $this->application([TicketPrinter::class], $this->channelsOf(['printer']), [ComposableUnit::fromArray(self::PRINTER)]);
    }

    public function test_message_is_not_sent_to_a_unit_when_the_application_handler_that_follows_is_not_asynchronous(): void
    {
        $ticketing = new class () {
            private array $stored = [];

            #[CommandHandler('ticket.request', outputChannelName: 'ticketing.print')]
            public function request(string $ticket): string
            {
                return $ticket;
            }

            #[Orchestrator(inputChannelName: 'ticketing.print')]
            public function print(): array
            {
                return ['ticket.print', 'ticketing.storeTicket'];
            }

            #[InternalHandler('ticketing.storeTicket')]
            public function store(string $ticket): void
            {
                $this->stored[] = $ticket;
            }
        };
        $shop = $this->application([$ticketing], $this->channelsOf(['printer']), [ComposableUnit::fromArray(self::PRINTER)]);

        $this->expectExceptionMessage("Message was not sent to handler `ticket.print` of composable unit `printer`: after it the message has to visit `ticketing.storeTicket`, which it cannot be sent back to, because `ticketing.storeTicket` runs in process in this application and is reached through no queue. Make that handler asynchronous, for example #[Asynchronous('async')] on a queue channel of the transport the units are on, so the unit returns the result to its queue, or, when it is a command handler of the service application, name its queue channel with ExposedCommandHandler, or end the flow in the unit and continue from an event or command this application handles.");

        $shop->sendCommandWithRouting('ticket.request', 'ticket-1');
    }

    /**
     * @param array<int|string, object|string> $handlers
     * @param array<int|string, MessageChannelBuilder> $channels
     * @param list<object> $extensionObjects
     */
    private function applicationTestedAlone(ComposableUnit $unit): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), SimpleMessageChannelBuilder::createQueueChannel('shop_app'), $unit],
            enabledModules: [],
            testConfiguration: TestConfiguration::createWithDefaults()->withSpyOnChannel('printer'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function unit(string $name, array $handlers, array $channels, array $extensionObjects = [], string $serviceName = 'shop'): FlowTestSupport
    {
        return EcotoneLite::composableUnitFlowTesting(
            $name,
            array_map(static fn (object|string $handler): string => is_object($handler) ? $handler::class : $handler, array_values($handlers)),
            array_values(array_filter($handlers, is_object(...))),
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName($serviceName),
                ...array_values($channels),
                ...$extensionObjects,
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

    /**
     * @param list<string> $steps
     */
    private function fulfilmentContinuingWith(array $steps): object
    {
        return new class ($steps) {
            private array $picked = [];
            private array $receivedHeaderNames = [];

            public function __construct(private array $steps)
            {
            }

            #[CommandHandler('fulfilment.request', outputChannelName: 'fulfilment.flow')]
            public function request(string $items): string
            {
                return $items;
            }

            #[Orchestrator(inputChannelName: 'fulfilment.flow')]
            public function flow(): array
            {
                return $this->steps;
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('fulfilment.picked', endpointId: 'fulfilment.picked.endpoint')]
            public function picked(string $items, #[Headers] array $headers): void
            {
                $this->picked[$headers[MessageHeaders::MESSAGE_CORRELATION_ID]] = $items;
                $this->receivedHeaderNames = array_keys($headers);
            }

            #[QueryHandler('fulfilment.allPicked')]
            public function allPicked(): array
            {
                return $this->picked;
            }

            #[QueryHandler('fulfilment.receivedHeaderNames')]
            public function receivedHeaderNames(): array
            {
                return $this->receivedHeaderNames;
            }
        };
    }

    private function warehousePickingEveryItem(): object
    {
        return new class () {
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pick', endpointId: 'warehouse.pick.endpoint', outputChannelName: 'warehouse.split')]
            public function pick(string $items): array
            {
                return explode(' ', $items);
            }

            #[Splitter('warehouse.split', endpointId: 'warehouse.split.endpoint', outputChannelName: 'warehouse.pickItem', gatherChannelName: 'warehouse.pack')]
            public function split(array $items): array
            {
                return $items;
            }

            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pickItem', endpointId: 'warehouse.pickItem.endpoint')]
            public function pickItem(string $item): string
            {
                return strtoupper($item);
            }

            #[Gathered]
            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.pack', endpointId: 'warehouse.pack.endpoint')]
            public function pack(GatheredParts $parts): string
            {
                return implode('+', $parts->results);
            }
        };
    }

    private function printingHandler(): object
    {
        return new class () {
            #[Asynchronous('printer')]
            #[CommandHandler('ticket.print', endpointId: 'ticket.print.endpoint')]
            public function print(string $ticket): void
            {
            }
        };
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

    private function orderAggregate(): string
    {
        return (new #[Aggregate] class () {
            use WithEvents;

            #[Identifier]
            private string $orderId;

            #[CommandHandler('orders.open')]
            public static function open(string $orderId): self
            {
                $order = new self();
                $order->orderId = $orderId;
                $order->recordThat(new OrderWasPlaced($orderId));

                return $order;
            }
        })::class;
    }
}

#[NamedEvent('order.was_placed')]
final class OrderWasPlaced
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class TicketWasRequested
{
    public function __construct(public readonly string $ticket)
    {
    }
}

interface TicketPrinter
{
    #[MessageGateway('ticket.print')]
    public function print(string $ticket): string;
}
