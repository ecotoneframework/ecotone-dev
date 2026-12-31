<?php

declare(strict_types=1);

namespace Test\Ecotone\Composable\Feature\SagasAndWorkflows;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Router;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\Attribute\TargetIdentifier;
use Ecotone\Api\Attribute\Transformer;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Modelling\WithEvents;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class SagasAndWorkflowsTest extends TestCase
{
    private const EVENTS = [
        OrderWasPlaced::class,
        PaymentWasTaken::class,
        ParcelWasDispatched::class,
        ParcelWasDelivered::class,
        OrderWasCancelled::class,
        ShipmentWasScheduled::class,
        OrderWasShipped::class,
        DeliveryDeadlineWasSet::class,
        PurchaseWasMade::class,
    ];

    public function test_saga_of_a_unit_is_started_by_its_static_event_handler_on_an_event_published_by_the_application(): void
    {
        [$shop, $shipping] = $this->shopWithShippingUnit();

        $shop->publishEvent(new OrderWasPlaced('order-1'));
        $this->consume($shipping, 'shipping');

        self::assertSame('scheduled', $shipping->getSaga($this->shipmentSaga(), 'order-1')->status());
    }

    public function test_saga_of_a_unit_is_continued_by_an_event_of_the_application_resolving_the_saga_with_identifier_mapping(): void
    {
        [$shop, $shipping] = $this->shopWithShippingUnit();
        $shop->publishEvent(new OrderWasPlaced('order-1'));

        $shop->publishEvent(new PaymentWasTaken('order-1'));
        $this->consume($shipping, 'shipping');

        self::assertSame('paid', $shipping->getSaga($this->shipmentSaga(), 'order-1')->status());
    }

    public function test_saga_of_a_unit_is_continued_by_an_event_of_the_application_resolving_the_saga_with_identifier_metadata_mapping(): void
    {
        [$shop, $shipping] = $this->shopWithShippingUnit();
        $shop->publishEvent(new OrderWasPlaced('order-1'));

        $shop->publishEvent(new ParcelWasDispatched('parcel-9'), ['orderReference' => 'order-1']);
        $this->consume($shipping, 'shipping');

        self::assertSame('dispatched as parcel-9', $shipping->getSaga($this->shipmentSaga(), 'order-1')->status());
    }

    public function test_saga_of_a_unit_is_continued_by_an_event_of_the_application_resolving_the_saga_with_a_target_identifier(): void
    {
        [$shop, $shipping] = $this->shopWithShippingUnit();
        $shop->publishEvent(new OrderWasPlaced('order-1'));

        $shop->publishEvent(new ParcelWasDelivered('order-1'));
        $this->consume($shipping, 'shipping');

        self::assertSame('delivered', $shipping->getSaga($this->shipmentSaga(), 'order-1')->status());
    }

    public function test_event_of_the_application_for_a_missing_saga_is_dropped_by_the_unit_handler_with_drop_message_on_not_found_and_the_unit_keeps_consuming(): void
    {
        [$shop, $shipping] = $this->shopWithShippingUnit();

        $shop->publishEvent(new OrderWasCancelled('order-unknown'));
        $shop->publishEvent(new OrderWasPlaced('order-2'));
        $this->consume($shipping, 'shipping');

        self::assertSame('scheduled', $shipping->getSaga($this->shipmentSaga(), 'order-2')->status());
    }

    public function test_saga_command_handler_of_a_unit_handles_a_command_sent_with_the_command_bus_of_the_application(): void
    {
        [$shop, $shipping] = $this->shopWithShippingUnit();
        $shop->publishEvent(new OrderWasPlaced('order-1'));

        $shop->sendCommandWithRouting('shipping.hold', new HoldShipment('order-1', 'address check'));
        $this->consume($shipping, 'shipping');

        self::assertSame('on hold: address check', $shipping->getSaga($this->shipmentSaga(), 'order-1')->status());
    }

    public function test_output_channel_of_a_unit_saga_handler_continues_in_another_handler_of_the_unit_with_the_result(): void
    {
        [$shop, $shipping] = $this->shopWithShippingUnit();
        $shop->publishEvent(new OrderWasPlaced('order-1'));

        $shop->publishEvent(new PaymentWasTaken('order-1'));
        $this->consume($shipping, 'shipping');

        self::assertSame(['order-1'], $shipping->sendQueryWithRouting('shipping.picked'));
    }

    public function test_output_channel_of_an_application_saga_handler_naming_a_command_of_a_unit_sends_the_result_there(): void
    {
        [$shop, $warehouse] = $this->shopWithFulfilmentSagaAndWarehouseUnit();
        $shop->publishEvent(new OrderWasPlaced('order-1'));

        $shop->publishEvent(new PaymentWasTaken('order-1'));
        self::assertSame('paid', $shop->getSaga($this->fulfilmentSaga(), 'order-1')->status());
        self::assertSame([], $warehouse->sendQueryWithRouting('warehouse.picked'));

        $this->consume($warehouse, 'warehouse');

        self::assertSame(['order-1'], $warehouse->sendQueryWithRouting('warehouse.picked'));
    }

    public function test_event_recorded_by_a_saga_of_a_unit_reaches_the_handlers_of_the_unit_and_never_the_application(): void
    {
        [$shop, $shipping] = $this->shopWithShippingUnit();

        $shop->publishEvent(new OrderWasPlaced('order-1'));
        $this->consume($shipping, 'shipping');
        $this->consume($shop, 'shop_app');
        $this->consume($shipping, 'shipping');
        $this->consume($shop, 'shop_app');

        self::assertSame(['order-1'], $shipping->sendQueryWithRouting('shipping.notified'));
        self::assertSame([], $shop->sendQueryWithRouting('storefront.scheduled'));
    }

    public function test_event_recorded_by_a_saga_of_the_application_reaches_the_subscriber_of_a_unit(): void
    {
        [$shop, $warehouse] = $this->shopWithFulfilmentSagaAndWarehouseUnit();

        $shop->publishEvent(new OrderWasPlaced('order-1'));
        self::assertSame([], $warehouse->sendQueryWithRouting('warehouse.announced'));

        $this->consume($warehouse, 'warehouse');

        self::assertSame(['order-1'], $warehouse->sendQueryWithRouting('warehouse.announced'));
    }

    public function test_saga_of_the_application_is_started_by_the_result_of_a_unit_handler(): void
    {
        $returns = new class () {
            #[CommandHandler('returns.request', outputChannelName: 'returns.inspecting')]
            public function request(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'returns.inspecting')]
            public function inspecting(): array
            {
                return ['inspection.inspect', 'returns.open'];
            }
        };
        $inspector = new class () {
            #[Asynchronous('inspection')]
            #[InternalHandler('inspection.inspect', endpointId: 'inspection.inspect.endpoint')]
            public function inspect(string $orderId): ParcelWasInspected
            {
                return new ParcelWasInspected($orderId, 'damaged');
            }
        };
        $refundSaga = (new #[Saga] class () {
            private string $verdict;

            #[Identifier]
            private string $orderId;

            #[Asynchronous('shop_app')]
            #[CommandHandler('returns.open', endpointId: 'returns.open.endpoint')]
            public static function open(ParcelWasInspected $inspection): self
            {
                $refund = new self();
                $refund->orderId = $inspection->orderId;
                $refund->verdict = $inspection->verdict;

                return $refund;
            }

            public function verdict(): string
            {
                return $this->verdict;
            }
        })::class;
        $channels = $this->channelsOf(['shop_app', 'inspection']);
        $inspection = $this->unit('inspection', [$inspector, ParcelWasInspected::class, $this->jsonConverter()], $channels);
        $shop = $this->application([$returns, $refundSaga, ParcelWasInspected::class, $this->jsonConverter()], $channels, [$this->configurationOf($inspection)]);

        $shop->sendCommandWithRouting('returns.request', 'order-1');
        $this->consume($inspection, 'inspection');
        $this->consume($shop, 'shop_app');

        self::assertSame('damaged', $shop->getSaga($refundSaga, 'order-1')->verdict());
    }

    public function test_static_factory_and_action_of_a_unit_saga_listening_to_one_event_start_the_saga_once_and_continue_it_afterwards(): void
    {
        $loyaltySaga = (new #[Saga] class () {
            private int $purchases = 1;

            #[Identifier]
            private string $customerId;

            #[Asynchronous('loyalty')]
            #[EventHandler('purchase.was_made', endpointId: 'loyalty.whenPurchaseWasMade')]
            public static function enrol(PurchaseWasMade $event): self
            {
                $loyalty = new self();
                $loyalty->customerId = $event->customerId;

                return $loyalty;
            }

            #[EventHandler('purchase.was_made', endpointId: 'loyalty.whenPurchaseWasRepeated')]
            public function count(PurchaseWasMade $event): void
            {
                $this->purchases++;
            }

            public function purchases(): int
            {
                return $this->purchases;
            }
        })::class;
        $channels = $this->channelsOf(['loyalty']);
        $loyalty = $this->unit('loyalty', [$loyaltySaga, PurchaseWasMade::class, $this->jsonConverter()], $channels);
        $loyalty->runConsoleCommand('ecotone:composable:config', []);
        $configuration = $loyalty->getInMemoryConsoleWriter()->getWrittenContent();
        $shop = $this->application([PurchaseWasMade::class, $this->jsonConverter()], $channels, [ComposableUnit::fromJson($configuration)]);

        $shop->publishEvent(new PurchaseWasMade('customer-1'));
        $this->consume($loyalty, 'loyalty');
        self::assertSame(1, $loyalty->getSaga($loyaltySaga, 'customer-1')->purchases());

        $shop->publishEvent(new PurchaseWasMade('customer-1'));
        $this->consume($loyalty, 'loyalty');

        self::assertSame(2, $loyalty->getSaga($loyaltySaga, 'customer-1')->purchases());
        self::assertSame(['loyalty.whenPurchaseWasMade' => 'loyalty'], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['handlers']);
        self::assertSame([['pattern' => 'purchase.was_made', 'handler' => 'loyalty.whenPurchaseWasMade']], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['subscriptions']);
    }

    public function test_long_running_saga_of_the_application_keeps_exchanging_messages_with_a_unit(): void
    {
        $rallySaga = (new #[Saga] class () {
            private int $returns = 0;

            #[Identifier]
            private string $rallyId;

            #[CommandHandler('table.serve', outputChannelName: 'table.rally')]
            public static function serve(string $rallyId): self
            {
                $rally = new self();
                $rally->rallyId = $rallyId;

                return $rally;
            }

            #[Asynchronous('shop_app')]
            #[CommandHandler('table.ball_returned', endpointId: 'table.ballReturned.endpoint', outputChannelName: 'table.rally', identifierMapping: ['rallyId' => 'payload'])]
            public function whenReturned(string $rallyId): ?string
            {
                $this->returns++;

                return $this->returns < 20 ? $this->rallyId : null;
            }

            public function returns(): int
            {
                return $this->returns;
            }
        })::class;
        $umpire = new class () {
            #[Orchestrator(inputChannelName: 'table.rally')]
            public function rally(): array
            {
                return ['player.return', 'table.ball_returned'];
            }
        };
        $opponent = new class () {
            private int $returned = 0;

            #[Asynchronous('player')]
            #[InternalHandler('player.return', endpointId: 'player.return.endpoint')]
            public function return(string $rallyId): string
            {
                $this->returned++;

                return $rallyId;
            }

            #[QueryHandler('player.returned')]
            public function returned(): int
            {
                return $this->returned;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'player']);
        $player = $this->unit('player', [$opponent], $channels);
        $shop = $this->application([$rallySaga, $umpire], $channels, [$this->configurationOf($player)]);

        $shop->sendCommandWithRouting('table.serve', 'rally-1');
        for ($exchange = 0; $exchange < 25; $exchange++) {
            $this->consume($player, 'player');
            $this->consume($shop, 'shop_app');
        }

        self::assertSame(20, $shop->getSaga($rallySaga, 'rally-1')->returns());
        self::assertSame(20, $player->sendQueryWithRouting('player.returned'));
    }

    public function test_long_running_saga_of_a_unit_is_driven_through_every_exchange_by_the_application(): void
    {
        $rallySaga = (new #[Saga] #[Asynchronous('table')] class () {
            private int $hits = 0;

            #[Identifier]
            private string $rallyId;

            #[CommandHandler('table.serve', endpointId: 'table.serve.endpoint')]
            public static function serve(string $rallyId): self
            {
                $rally = new self();
                $rally->rallyId = $rallyId;

                return $rally;
            }

            #[CommandHandler('table.hit', endpointId: 'table.hit.endpoint', identifierMapping: ['rallyId' => 'payload'])]
            public function hit(string $rallyId): ?string
            {
                $this->hits++;

                return $this->hits < 20 ? $this->rallyId : null;
            }

            public function hits(): int
            {
                return $this->hits;
            }
        })::class;
        $coach = new class () {
            private int $called = 0;

            #[CommandHandler('coach.start', outputChannelName: 'coach.serving')]
            public function start(string $rallyId): string
            {
                return $rallyId;
            }

            #[Orchestrator(inputChannelName: 'coach.serving')]
            public function serving(): array
            {
                return ['table.serve', 'coach.next'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('coach.next', endpointId: 'coach.next.endpoint', outputChannelName: 'coach.rally')]
            public function next(string $rallyId): string
            {
                $this->called++;

                return $rallyId;
            }

            #[Orchestrator(inputChannelName: 'coach.rally')]
            public function rally(): array
            {
                return ['table.hit', 'coach.next'];
            }

            #[QueryHandler('coach.called')]
            public function called(): int
            {
                return $this->called;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'table']);
        $table = $this->unit('table', [$rallySaga], $channels);
        $shop = $this->application([$coach], $channels, [$this->configurationOf($table)]);

        $shop->sendCommandWithRouting('coach.start', 'rally-1');
        for ($exchange = 0; $exchange < 25; $exchange++) {
            $this->consume($table, 'table');
            $this->consume($shop, 'shop_app');
        }

        self::assertSame(20, $table->getSaga($rallySaga, 'rally-1')->hits());
        self::assertSame(20, $shop->sendQueryWithRouting('coach.called'));
    }

    public function test_delayed_saga_handler_of_a_unit_times_out_a_saga_started_by_an_event_of_the_application(): void
    {
        $deadlineSaga = (new #[Saga] class () {
            use WithEvents;

            private bool $expired = false;

            #[Identifier]
            private string $orderId;

            #[Asynchronous('delivery')]
            #[EventHandler('order.was_shipped', endpointId: 'delivery.whenOrderWasShipped')]
            public static function start(OrderWasShipped $event): self
            {
                $deadline = new self();
                $deadline->orderId = $event->orderId;
                $deadline->recordThat(new DeliveryDeadlineWasSet($event->orderId));

                return $deadline;
            }

            #[Asynchronous('delivery_deadlines')]
            #[Delayed(seconds: 30)]
            #[EventHandler('delivery.deadline_was_set', endpointId: 'delivery.whenDeadlinePassed')]
            public function expire(DeliveryDeadlineWasSet $event): void
            {
                $this->expired = true;
            }

            public function isExpired(): bool
            {
                return $this->expired;
            }
        })::class;
        $channels = $this->channelsOf(['delivery', 'delivery_deadlines']);
        $delivery = EcotoneLite::composableUnitFlowTesting(
            'delivery',
            [$deadlineSaga, ...self::EVENTS, $this->jsonConverter()::class],
            [$this->jsonConverter()],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), ...array_values($channels)],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-11-10 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $shop = $this->application([...self::EVENTS, $this->jsonConverter()], $channels, [$this->configurationOf($delivery)]);
        $shop->publishEvent(new OrderWasShipped('order-1'));
        $this->consume($delivery, 'delivery');

        $delivery->advanceTimeBy(Duration::seconds(29));
        $this->consume($delivery, 'delivery_deadlines');
        self::assertFalse($delivery->getSaga($deadlineSaga, 'order-1')->isExpired());

        $delivery->advanceTimeBy(Duration::seconds(1));
        $this->consume($delivery, 'delivery_deadlines');

        self::assertTrue($delivery->getSaga($deadlineSaga, 'order-1')->isExpired());
    }

    public function test_flow_hops_from_the_application_to_a_unit_back_to_the_application_and_ends_in_another_unit(): void
    {
        $cart = new class () {
            #[CommandHandler('cart.checkout', outputChannelName: 'cart.pricing')]
            public function checkout(int $net): int
            {
                return $net;
            }

            #[Orchestrator(inputChannelName: 'cart.pricing')]
            public function pricing(): array
            {
                return ['tax.add', 'cart.round'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('cart.round', endpointId: 'cart.round.endpoint', outputChannelName: 'invoice.issue')]
            public function round(int $gross): int
            {
                return intdiv($gross, 10) * 10;
            }
        };
        $taxHandler = new class () {
            #[Asynchronous('tax')]
            #[InternalHandler('tax.add', endpointId: 'tax.add.endpoint')]
            public function add(int $net): int
            {
                return $net + 23;
            }
        };
        $invoiceHandler = new class () {
            private array $issued = [];

            #[Asynchronous('invoice')]
            #[InternalHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(int $amount): void
            {
                $this->issued[] = $amount;
            }

            #[QueryHandler('invoice.issued')]
            public function issued(): array
            {
                return $this->issued;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'tax', 'invoice']);
        $tax = $this->unit('tax', [$taxHandler], [$channels['tax'], $channels['shop_app']]);
        $invoice = $this->unit('invoice', [$invoiceHandler], [$channels['invoice']]);
        $shop = $this->application([$cart], $channels, [$this->configurationOf($tax), $this->configurationOf($invoice)]);

        $shop->sendCommandWithRouting('cart.checkout', 100);
        $this->consume($shop, 'shop_app');
        $this->consume($invoice, 'invoice');
        $this->consume($tax, 'tax');
        $this->consume($invoice, 'invoice');
        self::assertSame([], $invoice->sendQueryWithRouting('invoice.issued'));

        $this->consume($shop, 'shop_app');
        $this->consume($invoice, 'invoice');

        self::assertSame([120], $invoice->sendQueryWithRouting('invoice.issued'));
    }

    public function test_unit_handler_returning_nothing_in_the_middle_of_a_flow_sends_nothing_to_the_unit_that_follows(): void
    {
        $checkout = new class () {
            #[CommandHandler('checkout.pay', outputChannelName: 'checkout.paying')]
            public function pay(int $amount): int
            {
                return $amount;
            }

            #[Orchestrator(inputChannelName: 'checkout.paying')]
            public function paying(): array
            {
                return ['fraud.screen', 'ledger.book'];
            }
        };
        $fraudHandler = new class () {
            #[Asynchronous('fraud')]
            #[InternalHandler('fraud.screen', endpointId: 'fraud.screen.endpoint')]
            public function screen(int $amount): ?int
            {
                return $amount > 1000 ? null : $amount;
            }
        };
        $ledgerHandler = new class () {
            private array $booked = [];

            #[Asynchronous('ledger')]
            #[InternalHandler('ledger.book', endpointId: 'ledger.book.endpoint')]
            public function book(int $amount): void
            {
                $this->booked[] = $amount;
            }

            #[QueryHandler('ledger.booked')]
            public function booked(): array
            {
                return $this->booked;
            }
        };
        $channels = $this->channelsOf(['fraud', 'ledger']);
        $fraud = $this->unit('fraud', [$fraudHandler], $channels);
        $ledger = $this->unit('ledger', [$ledgerHandler], [$channels['ledger']]);
        $shop = $this->application([$checkout], $channels, [$this->configurationOf($fraud), $this->configurationOf($ledger)]);

        $shop->sendCommandWithRouting('checkout.pay', 5000);
        $shop->sendCommandWithRouting('checkout.pay', 40);
        $this->consume($fraud, 'fraud');
        $this->consume($ledger, 'ledger');

        self::assertSame([40], $ledger->sendQueryWithRouting('ledger.booked'));
    }

    public function test_headers_changed_by_an_application_handler_travel_with_the_message_to_the_unit_handler_its_output_channel_names(): void
    {
        $pricing = new class () {
            #[CommandHandler('pricing.order', outputChannelName: 'pricing.classify')]
            public function order(int $amount): int
            {
                return $amount;
            }

            #[InternalHandler('pricing.classify', outputChannelName: 'loyalty.reward', changingHeaders: true)]
            public function classify(int $amount): array
            {
                return ['customerTier' => $amount > 100 ? 'gold' : 'silver'];
            }
        };
        $loyaltyHandler = new class () {
            private array $rewarded = [];

            #[Asynchronous('loyalty')]
            #[InternalHandler('loyalty.reward', endpointId: 'loyalty.reward.endpoint')]
            public function reward(int $amount, #[Header('customerTier')] string $tier): void
            {
                $this->rewarded[] = "{$tier}:{$amount}";
            }

            #[QueryHandler('loyalty.rewarded')]
            public function rewarded(): array
            {
                return $this->rewarded;
            }
        };
        $channels = $this->channelsOf(['loyalty']);
        $loyalty = $this->unit('loyalty', [$loyaltyHandler], $channels);
        $shop = $this->application([$pricing], $channels, [$this->configurationOf($loyalty)]);

        $shop->sendCommandWithRouting('pricing.order', 250);
        $this->consume($loyalty, 'loyalty');

        self::assertSame(['gold:250'], $loyalty->sendQueryWithRouting('loyalty.rewarded'));
    }

    public function test_headers_changed_by_a_unit_handler_travel_with_the_message_to_the_application_handler_that_follows(): void
    {
        $pricing = new class () {
            private array $recorded = [];

            #[CommandHandler('pricing.order', outputChannelName: 'pricing.classifying')]
            public function order(int $amount): int
            {
                return $amount;
            }

            #[Orchestrator(inputChannelName: 'pricing.classifying')]
            public function classifying(): array
            {
                return ['loyalty.classify', 'pricing.record'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('pricing.record', endpointId: 'pricing.record.endpoint')]
            public function record(int $amount, #[Header('customerTier')] string $tier): void
            {
                $this->recorded[] = "{$tier}:{$amount}";
            }

            #[QueryHandler('pricing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $loyaltyHandler = new class () {
            #[Asynchronous('loyalty')]
            #[InternalHandler('loyalty.classify', endpointId: 'loyalty.classify.endpoint', changingHeaders: true)]
            public function classify(int $amount): array
            {
                return ['customerTier' => $amount > 100 ? 'gold' : 'silver'];
            }
        };
        $channels = $this->channelsOf(['shop_app', 'loyalty']);
        $loyalty = $this->unit('loyalty', [$loyaltyHandler], $channels);
        $shop = $this->application([$pricing], $channels, [$this->configurationOf($loyalty)]);

        $shop->sendCommandWithRouting('pricing.order', 250);
        $this->consume($loyalty, 'loyalty');
        $this->consume($shop, 'shop_app');

        self::assertSame(['gold:250'], $shop->sendQueryWithRouting('pricing.recorded'));
    }

    public function test_router_of_the_application_resolving_a_handler_of_a_unit_delivers_to_the_unit_owning_it(): void
    {
        $storefront = new class () {
            #[CommandHandler('shop.checkout', outputChannelName: 'shop.route')]
            public function checkout(string $orderId): string
            {
                return $orderId;
            }

            #[Router('shop.route')]
            public function route(string $orderId): string
            {
                return str_starts_with($orderId, 'vip-') ? 'concierge.welcome' : 'billing.charge';
            }
        };
        $channels = $this->channelsOf(['billing', 'concierge']);
        $billing = $this->unit('billing', [$this->billing()], [$channels['billing']]);
        $concierge = $this->unit('concierge', [$this->concierge()], [$channels['concierge']]);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing), $this->configurationOf($concierge)]);

        $shop->sendCommandWithRouting('shop.checkout', 'vip-1');
        $shop->sendCommandWithRouting('shop.checkout', 'order-2');
        $this->consume($billing, 'billing');
        $this->consume($concierge, 'concierge');

        self::assertSame(['order-2'], $billing->sendQueryWithRouting('billing.charged'));
        self::assertSame(['vip-1'], $concierge->sendQueryWithRouting('concierge.welcomed'));
    }

    public function test_router_of_the_application_returning_its_own_handler_and_a_handler_of_a_unit_delivers_to_both(): void
    {
        $storefront = new class () {
            private array $audited = [];

            #[CommandHandler('shop.confirm', outputChannelName: 'shop.fanout')]
            public function confirm(string $orderId): string
            {
                return $orderId;
            }

            #[Router('shop.fanout')]
            public function fanout(string $orderId): array
            {
                return ['shop.audit', 'billing.charge'];
            }

            #[InternalHandler('shop.audit')]
            public function audit(string $orderId): void
            {
                $this->audited[] = $orderId;
            }

            #[QueryHandler('shop.audited')]
            public function audited(): array
            {
                return $this->audited;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->billing()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('shop.confirm', 'order-3');
        self::assertSame(['order-3'], $shop->sendQueryWithRouting('shop.audited'));
        self::assertSame([], $billing->sendQueryWithRouting('billing.charged'));

        $this->consume($billing, 'billing');

        self::assertSame(['order-3'], $billing->sendQueryWithRouting('billing.charged'));
    }

    public function test_splitter_of_the_application_with_an_output_channel_naming_a_handler_of_a_unit_sends_every_item_to_the_unit(): void
    {
        $storefront = new class () {
            #[CommandHandler('shop.ship', outputChannelName: 'shop.split')]
            public function ship(array $items): array
            {
                return $items;
            }

            #[Splitter('shop.split', outputChannelName: 'billing.charge')]
            public function split(array $items): array
            {
                return $items;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->billing()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('shop.ship', ['apple', 'pear', 'plum']);
        $this->consume($billing, 'billing');

        self::assertSame(['apple', 'pear', 'plum'], $billing->sendQueryWithRouting('billing.charged'));
    }

    public function test_transformer_of_the_application_with_an_output_channel_naming_a_handler_of_a_unit_sends_the_transformed_payload_to_the_unit(): void
    {
        $storefront = new class () {
            #[CommandHandler('shop.normalize_order', outputChannelName: 'shop.normalize')]
            public function normalizeOrder(string $orderId): string
            {
                return $orderId;
            }

            #[Transformer('shop.normalize', outputChannelName: 'billing.charge')]
            public function normalize(string $orderId): string
            {
                return strtoupper($orderId);
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->billing()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('shop.normalize_order', 'order-4');
        $this->consume($billing, 'billing');

        self::assertSame(['ORDER-4'], $billing->sendQueryWithRouting('billing.charged'));
    }

    public function test_unit_step_with_its_own_output_channel_keeps_the_rest_of_the_routing_slip_and_the_result_returns_to_the_application(): void
    {
        $checkout = new class () {
            private array $confirmed = [];

            #[CommandHandler('checkout.start', outputChannelName: 'checkout.process')]
            public function start(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'checkout.process')]
            public function process(): array
            {
                return ['checkout.validate', 'payment.charge', 'checkout.confirm'];
            }

            #[InternalHandler('checkout.validate')]
            public function validate(string $trail): string
            {
                return $trail . '>validated';
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('checkout.confirm', endpointId: 'checkout.confirm.endpoint')]
            public function confirm(string $trail): void
            {
                $this->confirmed[] = $trail;
            }

            #[QueryHandler('checkout.confirmed')]
            public function confirmed(): array
            {
                return $this->confirmed;
            }
        };
        $paymentHandler = new class () {
            #[Asynchronous('payment')]
            #[InternalHandler('payment.charge', endpointId: 'payment.charge.endpoint', outputChannelName: 'payment.score')]
            public function charge(string $trail): string
            {
                return $trail . '>charged';
            }

            #[Asynchronous('payment')]
            #[InternalHandler('payment.score', endpointId: 'payment.score.endpoint')]
            public function score(string $trail): string
            {
                return $trail . '>scored';
            }
        };
        $channels = $this->channelsOf(['shop_app', 'payment']);
        $payment = $this->unit('payment', [$paymentHandler], $channels);
        $shop = $this->application([$checkout], $channels, [$this->configurationOf($payment)]);

        $shop->sendCommandWithRouting('checkout.start', 'order-1');
        $this->consume($shop, 'shop_app');
        self::assertSame([], $shop->sendQueryWithRouting('checkout.confirmed'));

        $this->consume($payment, 'payment');
        $this->consume($shop, 'shop_app');

        self::assertSame(['order-1>validated>charged>scored'], $shop->sendQueryWithRouting('checkout.confirmed'));
    }

    public function test_router_inside_a_unit_is_an_in_process_step_that_is_not_asynchronous_and_not_part_of_the_configuration(): void
    {
        $channels = $this->channelsOf(['shop_app', 'desk']);
        $desk = $this->unit('desk', [$this->routingDesk()], $channels);
        $desk->runConsoleCommand('ecotone:composable:config', []);
        $configuration = $desk->getInMemoryConsoleWriter()->getWrittenContent();
        $shop = $this->application([$this->supportOffice()], $channels, [ComposableUnit::fromJson($configuration)]);

        $shop->sendCommandWithRouting('support.receive', 'urgent-1');
        $shop->sendCommandWithRouting('support.receive', 'ticket-2');
        $this->consume($desk, 'desk');
        $this->consume($shop, 'shop_app');

        self::assertSame(['desk.escalate' => 'desk', 'desk.file' => 'desk', 'desk.receive' => 'desk'], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['handlers']);
        self::assertSame(['escalated:urgent-1', 'filed:ticket-2'], $shop->sendQueryWithRouting('support.answered'));
    }

    public function test_splitter_inside_a_unit_is_an_in_process_step_that_is_not_asynchronous_and_not_part_of_the_configuration(): void
    {
        $handler = new class () {
            private array $packed = [];

            #[Asynchronous('warehouse')]
            #[CommandHandler('warehouse.pack', endpointId: 'warehouse.pack.endpoint', outputChannelName: 'warehouse.split')]
            public function pack(string $items): array
            {
                return explode(' ', $items);
            }

            #[Splitter('warehouse.split', outputChannelName: 'warehouse.packItem')]
            public function split(array $items): array
            {
                return $items;
            }

            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.packItem', endpointId: 'warehouse.packItem.endpoint')]
            public function packItem(string $item): void
            {
                $this->packed[] = $item;
            }

            #[QueryHandler('warehouse.packed')]
            public function packed(): array
            {
                return $this->packed;
            }
        };
        $channels = $this->channelsOf(['warehouse']);
        $warehouse = $this->unit('warehouse', [$handler], $channels);
        $warehouse->runConsoleCommand('ecotone:composable:config', []);
        $configuration = $warehouse->getInMemoryConsoleWriter()->getWrittenContent();
        $shop = $this->application([], $channels, [ComposableUnit::fromJson($configuration)]);

        $shop->sendCommandWithRouting('warehouse.pack', 'pen ink');
        $this->consume($warehouse, 'warehouse');

        self::assertSame(['warehouse.pack' => 'warehouse', 'warehouse.packItem' => 'warehouse'], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['handlers']);
        self::assertSame(['pen', 'ink'], $warehouse->sendQueryWithRouting('warehouse.packed'));
    }

    public function test_transformer_inside_a_unit_is_an_in_process_step_that_is_not_asynchronous_and_not_part_of_the_configuration(): void
    {
        $handler = new class () {
            #[Asynchronous('desk')]
            #[CommandHandler('desk.receive', endpointId: 'desk.receive.endpoint', outputChannelName: 'desk.normalize')]
            public function receive(string $ticket): string
            {
                return $ticket;
            }

            #[Transformer('desk.normalize', outputChannelName: 'desk.file')]
            public function normalize(string $ticket): string
            {
                return strtoupper($ticket);
            }

            #[Asynchronous('desk')]
            #[InternalHandler('desk.file', endpointId: 'desk.file.endpoint')]
            public function file(string $ticket): string
            {
                return "filed:{$ticket}";
            }
        };
        $channels = $this->channelsOf(['shop_app', 'desk']);
        $desk = $this->unit('desk', [$handler], $channels);
        $desk->runConsoleCommand('ecotone:composable:config', []);
        $configuration = $desk->getInMemoryConsoleWriter()->getWrittenContent();
        $shop = $this->application([$this->supportOffice()], $channels, [ComposableUnit::fromJson($configuration)]);

        $shop->sendCommandWithRouting('support.receive', 'ticket-2');
        $this->consume($desk, 'desk');
        $this->consume($shop, 'shop_app');

        self::assertSame(['desk.file' => 'desk', 'desk.receive' => 'desk'], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['handlers']);
        self::assertSame(['filed:TICKET-2'], $shop->sendQueryWithRouting('support.answered'));
    }

    public function test_orchestrator_of_a_unit_is_a_handler_the_application_addresses_by_name_and_the_result_of_its_steps_returns_to_the_application(): void
    {
        $restaurant = new class () {
            private array $served = [];

            #[CommandHandler('restaurant.order', outputChannelName: 'restaurant.serving')]
            public function order(string $dish): string
            {
                return $dish;
            }

            #[Orchestrator(inputChannelName: 'restaurant.serving')]
            public function serving(): array
            {
                return ['kitchen.cook', 'restaurant.serve'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('restaurant.serve', endpointId: 'restaurant.serve.endpoint')]
            public function serve(string $dish): void
            {
                $this->served[] = $dish;
            }

            #[QueryHandler('restaurant.served')]
            public function served(): array
            {
                return $this->served;
            }
        };
        $cook = new class () {
            #[Asynchronous('kitchen')]
            #[Orchestrator(inputChannelName: 'kitchen.cook', endpointId: 'kitchen.cook.endpoint')]
            public function cook(): array
            {
                return ['kitchen.chop', 'kitchen.fry'];
            }

            #[Asynchronous('kitchen')]
            #[InternalHandler('kitchen.chop', endpointId: 'kitchen.chop.endpoint')]
            public function chop(string $dish): string
            {
                return "{$dish}>chopped";
            }

            #[Asynchronous('kitchen')]
            #[InternalHandler('kitchen.fry', endpointId: 'kitchen.fry.endpoint')]
            public function fry(string $dish): string
            {
                return "{$dish}>fried";
            }
        };
        $channels = $this->channelsOf(['shop_app', 'kitchen']);
        $kitchen = $this->unit('kitchen', [$cook], $channels);
        $kitchen->runConsoleCommand('ecotone:composable:config', []);
        $configuration = $kitchen->getInMemoryConsoleWriter()->getWrittenContent();
        $shop = $this->application([$restaurant], $channels, [ComposableUnit::fromJson($configuration)]);

        $shop->sendCommandWithRouting('restaurant.order', 'potato');
        $this->consume($kitchen, 'kitchen');
        $this->consume($shop, 'shop_app');

        self::assertSame(['kitchen.chop' => 'kitchen', 'kitchen.cook' => 'kitchen', 'kitchen.fry' => 'kitchen'], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['handlers']);
        self::assertSame(['potato>chopped>fried'], $shop->sendQueryWithRouting('restaurant.served'));
    }

    public function test_orchestrator_of_a_unit_that_is_not_asynchronous_is_refused(): void
    {
        $cook = new class () {
            #[Orchestrator(inputChannelName: 'kitchen.cook')]
            public function cook(): array
            {
                return ['kitchen.chop'];
            }

            #[Asynchronous('kitchen')]
            #[InternalHandler('kitchen.chop', endpointId: 'kitchen.chop.endpoint')]
            public function chop(string $dish): string
            {
                return "{$dish}>chopped";
            }
        };

        $this->expectExceptionMessage('Handler ' . $cook::class . "::cook (`kitchen.cook`) of composable unit `kitchen` is not asynchronous, and a unit is reached through queues only: the service application could never run it. Add #[Asynchronous('kitchen')] to it and register that queue channel, for example AmqpBackedMessageChannelBuilder::create('kitchen'). Code that only this unit calls belongs in a plain method or a #[QueryHandler], which stay in process.");

        $this->unit('kitchen', [$cook], $this->channelsOf(['kitchen']));
    }

    public function test_message_whose_slip_starts_with_the_input_channel_of_a_router_of_a_unit_is_rejected_as_naming_no_exported_handler(): void
    {
        $channels = $this->channelsOf(['desk']);
        $desk = $this->unit('desk', [$this->routingDesk()], $channels);
        $this->sendFromOutside($channels['desk'], 'urgent-1', [MessageHeaders::ROUTING_SLIP => 'desk.route', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $this->expectExceptionMessage('Composable unit `desk` rejected a message received on `desk`: handler-not-exported. Its routing slip `desk.route` starts with `desk.route`, which is no handler reachable through `desk`, so nothing was invoked.');

        $this->consume($desk, 'desk');
    }

    public function test_message_whose_slip_starts_with_the_input_channel_of_a_splitter_of_a_unit_is_rejected_as_naming_no_exported_handler(): void
    {
        $handler = new class () {
            #[Splitter('warehouse.split', outputChannelName: 'warehouse.packItem')]
            public function split(array $items): array
            {
                return $items;
            }

            #[Asynchronous('warehouse')]
            #[InternalHandler('warehouse.packItem', endpointId: 'warehouse.packItem.endpoint')]
            public function packItem(string $item): void
            {
            }
        };
        $channels = $this->channelsOf(['warehouse']);
        $warehouse = $this->unit('warehouse', [$handler], $channels);
        $this->sendFromOutside($channels['warehouse'], '["pen","ink"]', [MessageHeaders::ROUTING_SLIP => 'warehouse.split', MessageHeaders::CONTENT_TYPE => MediaType::APPLICATION_JSON]);

        $this->expectExceptionMessage('Composable unit `warehouse` rejected a message received on `warehouse`: handler-not-exported. Its routing slip `warehouse.split` starts with `warehouse.split`, which is no handler reachable through `warehouse`, so nothing was invoked.');

        $this->consume($warehouse, 'warehouse');
    }

    private function routingDesk(): object
    {
        return new class () {
            #[Asynchronous('desk')]
            #[CommandHandler('desk.receive', endpointId: 'desk.receive.endpoint', outputChannelName: 'desk.route')]
            public function receive(string $ticket): string
            {
                return $ticket;
            }

            #[Router('desk.route')]
            public function route(string $ticket): string
            {
                return str_starts_with($ticket, 'urgent-') ? 'desk.escalate' : 'desk.file';
            }

            #[Asynchronous('desk')]
            #[InternalHandler('desk.escalate', endpointId: 'desk.escalate.endpoint')]
            public function escalate(string $ticket): string
            {
                return "escalated:{$ticket}";
            }

            #[Asynchronous('desk')]
            #[InternalHandler('desk.file', endpointId: 'desk.file.endpoint')]
            public function file(string $ticket): string
            {
                return "filed:{$ticket}";
            }
        };
    }

    private function supportOffice(): object
    {
        return new class () {
            private array $answered = [];

            #[CommandHandler('support.receive', outputChannelName: 'support.handling')]
            public function receive(string $ticket): string
            {
                return $ticket;
            }

            #[Orchestrator(inputChannelName: 'support.handling')]
            public function handling(): array
            {
                return ['desk.receive', 'support.answer'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('support.answer', endpointId: 'support.answer.endpoint')]
            public function answer(string $ticket): void
            {
                $this->answered[] = $ticket;
            }

            #[QueryHandler('support.answered')]
            public function answered(): array
            {
                return $this->answered;
            }
        };
    }

    private function billing(): object
    {
        return new class () {
            private array $charged = [];

            #[Asynchronous('billing')]
            #[InternalHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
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
    }

    private function concierge(): object
    {
        return new class () {
            private array $welcomed = [];

            #[Asynchronous('concierge')]
            #[InternalHandler('concierge.welcome', endpointId: 'concierge.welcome.endpoint')]
            public function welcome(string $orderId): void
            {
                $this->welcomed[] = $orderId;
            }

            #[QueryHandler('concierge.welcomed')]
            public function welcomed(): array
            {
                return $this->welcomed;
            }
        };
    }

    /**
     * @return array{FlowTestSupport, FlowTestSupport}
     */
    private function shopWithShippingUnit(): array
    {
        $dispatch = new class () {
            private array $picked = [];
            private array $notified = [];

            #[Asynchronous('shipping')]
            #[InternalHandler('shipping.pick', endpointId: 'shipping.pick.endpoint')]
            public function pick(string $orderId): void
            {
                $this->picked[] = $orderId;
            }

            #[Asynchronous('shipping')]
            #[EventHandler('shipment.*', endpointId: 'shipping.whenShipmentChanged')]
            public function notify(ShipmentWasScheduled $event): void
            {
                $this->notified[] = $event->orderId;
            }

            #[QueryHandler('shipping.picked')]
            public function picked(): array
            {
                return $this->picked;
            }

            #[QueryHandler('shipping.notified')]
            public function notified(): array
            {
                return $this->notified;
            }
        };
        $storefront = new class () {
            private array $scheduled = [];

            #[Asynchronous('shop_app')]
            #[EventHandler('shipment.was_scheduled', endpointId: 'storefront.whenShipmentWasScheduled')]
            public function when(ShipmentWasScheduled $event): void
            {
                $this->scheduled[] = $event->orderId;
            }

            #[QueryHandler('storefront.scheduled')]
            public function scheduled(): array
            {
                return $this->scheduled;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'shipping']);
        $shipping = $this->unit('shipping', [$this->shipmentSaga(), $dispatch, ...self::EVENTS, HoldShipment::class, $this->jsonConverter()], $channels);
        $shop = $this->application([$storefront, ...self::EVENTS, HoldShipment::class, $this->jsonConverter()], $channels, [$this->configurationOf($shipping)]);

        return [$shop, $shipping];
    }

    /**
     * @return array{FlowTestSupport, FlowTestSupport}
     */
    private function shopWithFulfilmentSagaAndWarehouseUnit(): array
    {
        $handler = new class () {
            private array $picked = [];
            private array $announced = [];

            #[Asynchronous('warehouse')]
            #[CommandHandler('warehouse.pick', endpointId: 'warehouse.pick.endpoint')]
            public function pick(string $orderId): void
            {
                $this->picked[] = $orderId;
            }

            #[Asynchronous('warehouse')]
            #[EventHandler('shipment.*', endpointId: 'warehouse.whenShipmentChanged')]
            public function announce(ShipmentWasScheduled $event): void
            {
                $this->announced[] = $event->orderId;
            }

            #[QueryHandler('warehouse.picked')]
            public function picked(): array
            {
                return $this->picked;
            }

            #[QueryHandler('warehouse.announced')]
            public function announced(): array
            {
                return $this->announced;
            }
        };
        $channels = $this->channelsOf(['warehouse']);
        $warehouse = $this->unit('warehouse', [$handler, ...self::EVENTS, $this->jsonConverter()], $channels);
        $shop = $this->application([$this->fulfilmentSaga(), ...self::EVENTS, $this->jsonConverter()], $channels, [$this->configurationOf($warehouse)]);

        return [$shop, $warehouse];
    }

    private function consume(FlowTestSupport $ecotone, string $channel): void
    {
        $ecotone->run($channel, ExecutionPollingMetadata::createWithFinishWhenNoMessages());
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

    private function shipmentSaga(): string
    {
        return (new #[Saga] #[Asynchronous('shipping')] class () {
            use WithEvents;

            private string $status = 'scheduled';

            #[Identifier]
            private string $orderId;

            #[EventHandler('order.was_placed', endpointId: 'shipping.whenOrderWasPlaced')]
            public static function schedule(OrderWasPlaced $event): self
            {
                $shipment = new self();
                $shipment->orderId = $event->orderId;
                $shipment->recordThat(new ShipmentWasScheduled($event->orderId));

                return $shipment;
            }

            #[EventHandler('payment.was_taken', endpointId: 'shipping.whenPaymentWasTaken', outputChannelName: 'shipping.pick', identifierMapping: ['orderId' => 'payload.reference'])]
            public function whenPaid(PaymentWasTaken $event): string
            {
                $this->status = 'paid';

                return $this->orderId;
            }

            #[EventHandler('parcel.was_dispatched', endpointId: 'shipping.whenParcelWasDispatched', identifierMetadataMapping: ['orderId' => 'orderReference'])]
            public function whenDispatched(ParcelWasDispatched $event): void
            {
                $this->status = 'dispatched as ' . $event->parcelNumber;
            }

            #[EventHandler('parcel.was_delivered', endpointId: 'shipping.whenParcelWasDelivered')]
            public function whenDelivered(ParcelWasDelivered $event): void
            {
                $this->status = 'delivered';
            }

            #[EventHandler('order.was_cancelled', endpointId: 'shipping.whenOrderWasCancelled', dropMessageOnNotFound: true)]
            public function whenCancelled(OrderWasCancelled $event): void
            {
                $this->status = 'cancelled';
            }

            #[CommandHandler('shipping.hold', endpointId: 'shipping.hold.endpoint')]
            public function hold(HoldShipment $command): void
            {
                $this->status = 'on hold: ' . $command->reason;
            }

            public function status(): string
            {
                return $this->status;
            }
        })::class;
    }

    private function fulfilmentSaga(): string
    {
        return (new #[Saga] class () {
            use WithEvents;

            private string $status = 'scheduled';

            #[Identifier]
            private string $orderId;

            #[EventHandler('order.was_placed', endpointId: 'fulfilment.whenOrderWasPlaced')]
            public static function schedule(OrderWasPlaced $event): self
            {
                $fulfilment = new self();
                $fulfilment->orderId = $event->orderId;
                $fulfilment->recordThat(new ShipmentWasScheduled($event->orderId));

                return $fulfilment;
            }

            #[EventHandler('payment.was_taken', endpointId: 'fulfilment.whenPaymentWasTaken', outputChannelName: 'warehouse.pick', identifierMapping: ['orderId' => 'payload.reference'])]
            public function whenPaid(PaymentWasTaken $event): string
            {
                $this->status = 'paid';

                return $this->orderId;
            }

            public function status(): string
            {
                return $this->status;
            }
        })::class;
    }

    private function sendFromOutside(MessageChannelBuilder $queue, string $payload, array $headers): void
    {
        EcotoneLite::bootstrapFlowTesting(extensionObjects: [$queue], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)
            ->sendDirectToChannel($queue->getMessageChannelName(), $payload, $headers);
    }
}

#[NamedEvent('order.was_placed')]
final class OrderWasPlaced
{
    public function __construct(public readonly string $orderId)
    {
    }
}

#[NamedEvent('payment.was_taken')]
final class PaymentWasTaken
{
    public function __construct(public readonly string $reference)
    {
    }
}

#[NamedEvent('parcel.was_dispatched')]
final class ParcelWasDispatched
{
    public function __construct(public readonly string $parcelNumber)
    {
    }
}

#[NamedEvent('parcel.was_delivered')]
final class ParcelWasDelivered
{
    #[TargetIdentifier('orderId')]
    public readonly string $deliveredOrderId;

    public function __construct(string $deliveredOrderId)
    {
        $this->deliveredOrderId = $deliveredOrderId;
    }
}

#[NamedEvent('order.was_cancelled')]
final class OrderWasCancelled
{
    public function __construct(public readonly string $orderId)
    {
    }
}

#[NamedEvent('shipment.was_scheduled')]
final class ShipmentWasScheduled
{
    public function __construct(public readonly string $orderId)
    {
    }
}

#[NamedEvent('order.was_shipped')]
final class OrderWasShipped
{
    public function __construct(public readonly string $orderId)
    {
    }
}

#[NamedEvent('delivery.deadline_was_set')]
final class DeliveryDeadlineWasSet
{
    public function __construct(public readonly string $orderId)
    {
    }
}

#[NamedEvent('purchase.was_made')]
final class PurchaseWasMade
{
    public function __construct(public readonly string $customerId)
    {
    }
}

final class HoldShipment
{
    public function __construct(public readonly string $orderId, public readonly string $reason)
    {
    }
}

final class ParcelWasInspected
{
    public function __construct(public readonly string $orderId, public readonly string $verdict)
    {
    }
}
