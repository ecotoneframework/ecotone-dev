<?php

declare(strict_types=1);

namespace Test\Ecotone\Composable\Feature\ServiceHandlers;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Conversion\Converter as PayloadConverter;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class ServiceHandlersTest extends TestCase
{
    private const BILLING = [
        'unitVersion' => 1,
        'service' => 'shop',
        'unit' => 'billing',
        'transport' => 'in-memory',
        'handlers' => ['invoice.issue' => 'billing'],
        'commands' => ['invoice.issue' => 'invoice.issue'],
        'subscriptions' => [],
    ];

    public function test_command_handler_of_a_unit_is_named_and_reached_by_its_routing_key_and_not_by_its_endpoint_id(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.chargeEndpoint')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $billing->runConsoleCommand('ecotone:composable:config', []);
        $configuration = $billing->getInMemoryConsoleWriter()->getWrittenContent();
        $shop = $this->application([], $channels, [ComposableUnit::fromJson($configuration)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $this->consume($billing, 'billing');

        self::assertSame(['billing.charge' => 'billing'], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['handlers']);
        self::assertSame(['order-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_command_sent_by_its_class_to_a_handler_of_a_unit_is_refused_at_the_application(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(ChargeCustomer $command): void
            {
                $this->recorded[] = $command->orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler, ChargeCustomer::class, $this->jsonConverter()], $channels);
        $shop = $this->application([ChargeCustomer::class, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $refusal = null;
        try {
            $shop->sendCommand(new ChargeCustomer('order-1'));
        } catch (Throwable $exception) {
            $refusal = $exception->getMessage();
        }
        $this->consume($billing, 'billing');

        self::assertStringContainsString(ChargeCustomer::class, (string) $refusal);
        self::assertStringContainsString(' This application sends to composable units (ComposableUnit): a command handled by a unit is reached by its routing key only, so send it with CommandBus::sendWithRouting(), and make sure the configuration of that unit, printed with its console command ecotone:composable:config, lists the command and is the one passed to ComposableUnit.', (string) $refusal);
        self::assertSame([], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_command_object_sent_by_the_application_arrives_as_the_same_class_in_the_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(ChargeCustomer $command): void
            {
                $this->recorded[] = $command->orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler, ChargeCustomer::class, $this->jsonConverter()], $channels);
        $shop = $this->application([ChargeCustomer::class, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('invoice.issue', new ChargeCustomer('order-1'));
        $this->consume($billing, 'billing');

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_command_object_sent_by_the_application_reaches_the_unit_as_json(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(string $body, #[Header(MessageHeaders::CONTENT_TYPE)] string $contentType): void
            {
                $this->recorded[] = [$body, $contentType];
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([ChargeCustomer::class, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('invoice.issue', new ChargeCustomer('order-1'));
        $this->consume($billing, 'billing');

        self::assertSame([['{"orderId":"order-1"}', 'application/json']], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_command_array_sent_by_the_application_arrives_as_an_array_in_the_unit_handler_declaring_one(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(array $command): void
            {
                $this->recorded[] = $command;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler, $this->jsonConverter()], $channels);
        $shop = $this->application([$this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('invoice.issue', ['orderId' => 'order-1', 'amount' => 100]);
        $this->consume($billing, 'billing');

        self::assertSame([['orderId' => 'order-1', 'amount' => 100]], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_command_object_of_the_application_arrives_as_the_own_class_of_the_unit_over_json_channels(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(ChargeCustomer $command): void
            {
                $this->recorded[] = $command->orderId;
            }
        };
        $channels = [SimpleMessageChannelBuilder::createQueueChannel('billing', conversionMediaType: MediaType::APPLICATION_JSON)];
        $billing = $this->unit('billing', [$handler, ChargeCustomer::class, $this->jsonConverter()], $channels);
        $shop = $this->application([CustomerChargeRequested::class, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('invoice.issue', new CustomerChargeRequested('order-1'));
        $this->consume($billing, 'billing');

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_result_object_of_a_unit_handler_arrives_as_the_own_class_of_the_application_handler_that_follows(): void
    {
        $orders = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[CommandHandler('orders.checkout', outputChannelName: 'orders.charging')]
            public function checkout(string $orderId): CustomerChargeRequested
            {
                return new CustomerChargeRequested($orderId);
            }

            #[Orchestrator(inputChannelName: 'orders.charging')]
            public function charging(): array
            {
                return ['billing.charge', 'orders.markCharged'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.markCharged', endpointId: 'orders.markCharged.endpoint')]
            public function markCharged(PaymentReceived $payment): void
            {
                $this->recorded[] = [$payment::class, $payment->orderId, $payment->receipt];
            }
        };
        $handler = new class () {
            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(ChargeCustomer $command): CustomerWasCharged
            {
                return new CustomerWasCharged($command->orderId, 'receipt-' . $command->orderId);
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler, ChargeCustomer::class, CustomerWasCharged::class, $this->jsonConverter()], $channels);
        $shop = $this->application([$orders, CustomerChargeRequested::class, PaymentReceived::class, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.checkout', 'order-1');
        $this->consume($shop, 'shop_app');
        self::assertSame([], $shop->sendQueryWithRouting('recorded'));

        $this->consume($billing, 'billing');
        $this->consume($shop, 'shop_app');

        self::assertSame([[PaymentReceived::class, 'order-1', 'receipt-order-1']], $shop->sendQueryWithRouting('recorded'));
    }

    public function test_result_array_of_a_unit_handler_arrives_as_an_array_in_the_application_handler_that_follows(): void
    {
        $orders = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[CommandHandler('orders.checkout', outputChannelName: 'orders.charging')]
            public function checkout(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'orders.charging')]
            public function charging(): array
            {
                return ['billing.charge', 'orders.markCharged'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.markCharged', endpointId: 'orders.markCharged.endpoint')]
            public function markCharged(array $payment): void
            {
                $this->recorded[] = $payment;
            }
        };
        $handler = new class () {
            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): array
            {
                return ['orderId' => $orderId, 'amount' => 100];
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler, $this->jsonConverter()], $channels);
        $shop = $this->application([$orders, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.checkout', 'order-1');
        $this->consume($billing, 'billing');
        $this->consume($shop, 'shop_app');

        self::assertSame([['orderId' => 'order-1', 'amount' => 100]], $shop->sendQueryWithRouting('recorded'));
    }

    public function test_unit_handler_returning_nothing_ends_the_flow_before_the_application_handler_that_follows(): void
    {
        $orders = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[CommandHandler('orders.checkout', outputChannelName: 'orders.charging')]
            public function checkout(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'orders.charging')]
            public function charging(): array
            {
                return ['billing.charge', 'orders.markCharged'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.markCharged', endpointId: 'orders.markCharged.endpoint')]
            public function markCharged(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.checkout', 'order-1');
        $this->consume($billing, 'billing');
        $this->consume($shop, 'shop_app');

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('recorded'));
        self::assertSame([], $shop->sendQueryWithRouting('recorded'));
    }

    public function test_command_sent_inside_a_unit_to_its_own_handler_is_handled_through_the_queue_of_the_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $billing = $this->unit('billing', [$handler], $this->channelsOf(['billing']));

        $billing->sendCommandWithRouting('billing.charge', 'order-1');
        self::assertSame([], $billing->sendQueryWithRouting('recorded'));

        $this->consume($billing, 'billing');

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_return_value_of_a_unit_command_handler_that_nothing_follows_is_discarded_and_the_sender_gets_no_reply(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): string
            {
                $this->recorded[] = $orderId;

                return 'receipt-' . $orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $reply = $shop->getCommandBus()->sendWithRouting('billing.charge', 'order-1');
        $this->consume($billing, 'billing');

        self::assertNull($reply);
        self::assertSame(['order-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_output_channel_of_an_application_command_handler_naming_a_command_of_a_unit_reaches_its_handler(): void
    {
        $orders = new class () {
            #[CommandHandler('orders.place', outputChannelName: 'billing.charge')]
            public function place(string $orderId): string
            {
                return $orderId . ':placed';
            }
        };
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.place', 'order-1');
        $this->consume($billing, 'billing');

        self::assertSame(['order-1:placed'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_unit_method_with_two_command_handler_attributes_is_reached_by_both_routing_keys(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            #[CommandHandler('billing.recharge', endpointId: 'billing.recharge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $shop->sendCommandWithRouting('billing.recharge', 'order-2');
        $this->consume($billing, 'billing');

        self::assertSame(['order-1', 'order-2'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_unit_method_with_command_and_event_handler_attributes_is_reached_as_both(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            #[EventHandler('order.placed', endpointId: 'billing.whenOrderPlaced')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $shop->publishEventWithRouting('order.placed', 'order-2');
        $this->consume($billing, 'billing');

        self::assertSame(['order-1', 'order-2'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_command_for_a_handler_on_the_second_queue_of_a_unit_is_delivered_to_that_queue_and_handled_once(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = 'charged:' . $orderId;
            }

            #[Asynchronous('billing_refunds')]
            #[CommandHandler('billing.refund', endpointId: 'billing.refund.endpoint')]
            public function refund(string $orderId): void
            {
                $this->recorded[] = 'refunded:' . $orderId;
            }
        };
        $channels = $this->channelsOf(['billing', 'billing_refunds']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.refund', 'order-1');
        $this->consume($billing, 'billing');
        self::assertSame([], $billing->sendQueryWithRouting('recorded'));

        $this->consume($billing, 'billing_refunds');
        $this->consume($billing, 'billing');
        $this->consume($billing, 'billing_refunds');

        self::assertSame(['refunded:order-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_application_refuses_its_asynchronous_command_handler_with_an_endpoint_id_for_a_command_a_unit_handles(): void
    {
        $handler = new class () {
            #[Asynchronous('shop_app')]
            #[CommandHandler('invoice.issue', endpointId: 'orders.issueInvoice')]
            public function issue(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage("The composable units cannot be registered in service `shop`. `command-duplicate`: command `invoice.issue` has a #[CommandHandler] in this application and is handled by `invoice.issue` of unit `billing`. A command is handled by exactly one handler in the whole service. Remove the #[CommandHandler] here, or remove it from unit `billing`, print that unit's configuration again with its console command ecotone:composable:config and pass the result to ComposableUnit.");

        $this->application([$handler], $this->channelsOf(['shop_app', 'billing']), [ComposableUnit::fromArray(self::BILLING)]);
    }

    public function test_event_published_by_the_application_with_a_routing_key_reaches_the_event_handler_of_a_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.placed', endpointId: 'billing.whenOrderPlaced')]
            public function when(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.placed', 'order-1');
        self::assertSame([], $billing->sendQueryWithRouting('recorded'));

        $this->consume($billing, 'billing');

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_named_event_object_published_by_an_application_handler_reaches_the_unit_as_the_same_class(): void
    {
        $orders = new class () {
            #[CommandHandler('orders.place')]
            public function place(string $orderId, EventBus $eventBus): void
            {
                $eventBus->publish(new CartWasCheckedOut($orderId));
            }
        };
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler('cart.checked_out', endpointId: 'billing.whenCartCheckedOut')]
            public function when(CartWasCheckedOut $event): void
            {
                $this->recorded[] = $event->cartId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler, CartWasCheckedOut::class, $this->jsonConverter()], $channels);
        $shop = $this->application([$orders, CartWasCheckedOut::class, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.place', 'order-1');
        $this->consume($billing, 'billing');

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_wildcard_subscription_of_a_unit_receives_only_the_events_matching_its_pattern(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler('*.placed', endpointId: 'billing.whenSomethingPlaced')]
            public function when(string $id): void
            {
                $this->recorded[] = $id;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.placed', 'order-1');
        $shop->publishEventWithRouting('invoice.placed', 'invoice-1');
        $shop->publishEventWithRouting('order.cancelled', 'order-2');
        $this->consume($billing, 'billing');

        self::assertSame(['order-1', 'invoice-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_each_event_handler_of_every_unit_matching_an_event_receives_it_exactly_once(): void
    {
        $billingHandler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.*', endpointId: 'billing.whenOrderChanged')]
            public function whenChanged(string $orderId): void
            {
                $this->recorded[] = 'changed:' . $orderId;
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.placed', endpointId: 'billing.whenOrderPlaced')]
            public function whenPlaced(string $orderId): void
            {
                $this->recorded[] = 'placed:' . $orderId;
            }
        };
        $shippingHandler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('shipping')]
            #[EventHandler('order.placed', endpointId: 'shipping.whenOrderPlaced')]
            public function whenPlaced(string $orderId): void
            {
                $this->recorded[] = 'placed:' . $orderId;
            }
        };
        $channels = $this->channelsOf(['billing', 'shipping']);
        $billing = $this->unit('billing', [$billingHandler], [$channels['billing']]);
        $shipping = $this->unit('shipping', [$shippingHandler], [$channels['shipping']]);
        $shop = $this->application([], $channels, [$this->configurationOf($billing), $this->configurationOf($shipping)]);

        $shop->publishEventWithRouting('order.placed', 'order-1');
        $this->consume($billing, 'billing');
        $this->consume($shipping, 'shipping');
        $this->consume($billing, 'billing');
        $this->consume($shipping, 'shipping');

        self::assertEqualsCanonicalizing(['changed:order-1', 'placed:order-1'], $billing->sendQueryWithRouting('recorded'));
        self::assertSame(['placed:order-1'], $shipping->sendQueryWithRouting('recorded'));
    }

    public function test_unit_event_handler_that_is_not_asynchronous_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[EventHandler('order.placed', endpointId: 'billing.whenOrderPlaced')]
            public function reachable(string $orderId): void
            {
            }

            #[EventHandler('order.placed', endpointId: 'billing.inProcessWhenOrderPlaced')]
            public function inProcess(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . "::inProcess (`billing.inProcessWhenOrderPlaced`) of composable unit `billing` is not asynchronous, and a unit is reached through queues only: the service application could never run it. Add #[Asynchronous('billing')] to it and register that queue channel, for example AmqpBackedMessageChannelBuilder::create('billing'). Code that only this unit calls belongs in a plain method or a #[QueryHandler], which stay in process.");

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_event_published_by_the_application_is_handled_in_process_by_its_own_handler_and_once_by_the_unit(): void
    {
        $orders = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[EventHandler('order.placed', endpointId: 'orders.whenOrderPlaced')]
            public function when(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }

            #[Asynchronous('shop_app')]
            #[CommandHandler('orders.archive', endpointId: 'orders.archive.endpoint')]
            public function archive(string $orderId): void
            {
                $this->recorded[] = 'archived:' . $orderId;
            }
        };
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.placed', endpointId: 'billing.whenOrderPlaced')]
            public function when(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler], [$channels['billing']]);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.placed', 'order-1');
        self::assertSame(['order-1'], $shop->sendQueryWithRouting('recorded'));

        $this->consume($shop, 'shop_app');
        $this->consume($billing, 'billing');
        $this->consume($shop, 'shop_app');
        $this->consume($billing, 'billing');

        self::assertSame(['order-1'], $shop->sendQueryWithRouting('recorded'));
        self::assertSame(['order-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_unit_event_handler_subscribed_by_a_named_event_class_without_a_routing_key_receives_the_event_of_the_application(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler(endpointId: 'billing.whenCartCheckedOut')]
            public function when(CartWasCheckedOut $event): void
            {
                $this->recorded[] = $event->cartId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler, CartWasCheckedOut::class, $this->jsonConverter()], $channels);
        $billing->runConsoleCommand('ecotone:composable:config', []);
        $configuration = $billing->getInMemoryConsoleWriter()->getWrittenContent();
        $shop = $this->application([CartWasCheckedOut::class, $this->jsonConverter()], $channels, [ComposableUnit::fromJson($configuration)]);

        $shop->publishEvent(new CartWasCheckedOut('cart-1'));
        $this->consume($billing, 'billing');

        self::assertSame([['pattern' => 'cart.checked_out', 'handler' => 'billing.whenCartCheckedOut']], json_decode($configuration, true, flags: JSON_THROW_ON_ERROR)['subscriptions']);
        self::assertSame(['cart-1'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_unit_event_handler_of_a_pattern_decodes_every_matching_event_into_the_class_it_declares(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler('cart.*', endpointId: 'billing.whenCartChanged')]
            public function when(CartChange $change): void
            {
                $this->recorded[] = $change->cartId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler, CartChange::class, $this->jsonConverter()], $channels);
        $shop = $this->application([CartWasCheckedOut::class, CartWasAbandoned::class, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->publishEvent(new CartWasCheckedOut('cart-1'));
        $shop->publishEvent(new CartWasAbandoned('cart-2'));
        $this->consume($billing, 'billing');

        self::assertSame(['cart-1', 'cart-2'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_unit_handler_declaring_a_union_for_its_message_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[CommandHandler('billing.record', endpointId: 'billing.record.endpoint')]
            public function record(CartWasCheckedOut|CartWasAbandoned $change): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::record of composable unit `billing` declares its message as `' . CartWasAbandoned::class . '|' . CartWasCheckedOut::class . '`, and a message from the service application carries no class name, so there is no telling which class to decode it into. Declare one concrete class holding the fields this handler reads, declare `array` or `string` to receive the body without a class, or read only headers with #[Header].');

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_unit_handler_declaring_an_abstract_class_for_its_message_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[InternalHandler('billing.record', endpointId: 'billing.record.endpoint')]
            public function record(AbstractCartChange $change): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::record of composable unit `billing` declares its message as `' . AbstractCartChange::class . '`, and a message from the service application carries no class name, so there is no telling which class to decode it into. Declare one concrete class holding the fields this handler reads, declare `array` or `string` to receive the body without a class, or read only headers with #[Header].');

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_unit_handler_declaring_a_nullable_class_for_its_message_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[EventHandler('cart.*', endpointId: 'billing.whenCartChanged')]
            public function when(?CartChange $change): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::when of composable unit `billing` declares its message as `' . CartChange::class . '|null`, and a message from the service application carries no class name, so there is no telling which class to decode it into. Declare one concrete class holding the fields this handler reads, declare `array` or `string` to receive the body without a class, or read only headers with #[Header].');

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_unit_command_handler_reading_only_headers_runs_without_the_body_being_decoded(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(#[Header('tenant')] string $tenant, #[Headers] array $headers): void
            {
                $this->recorded[] = [$tenant, $headers[MessageHeaders::CONTENT_TYPE]];
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', '{a body that is not json', 'application/json', ['tenant' => 'acme']);
        $this->consume($billing, 'billing');

        self::assertSame([['acme', 'application/json']], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_unit_event_handler_reading_only_headers_runs_without_the_body_being_decoded(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.placed', endpointId: 'billing.whenOrderPlaced')]
            public function when(#[Header('tenant')] string $tenant): void
            {
                $this->recorded[] = $tenant;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.placed', '{a body that is not json', 'application/json', ['tenant' => 'acme']);
        $this->consume($billing, 'billing');

        self::assertSame(['acme'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_application_handler_reading_only_headers_runs_after_a_unit_handler_without_the_result_being_decoded(): void
    {
        $orders = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[CommandHandler('orders.checkout', outputChannelName: 'orders.charging')]
            public function checkout(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'orders.charging')]
            public function charging(): array
            {
                return ['billing.charge', 'orders.markCharged'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.markCharged', endpointId: 'orders.markCharged.endpoint')]
            public function markCharged(#[Header('tenant')] string $tenant): void
            {
                $this->recorded[] = $tenant;
            }
        };
        $handler = new class () {
            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): CustomerWasCharged
            {
                return new CustomerWasCharged($orderId, 'receipt-' . $orderId);
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler, CustomerWasCharged::class, $this->jsonConverter()], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.checkout', 'order-1', metadata: ['tenant' => 'acme']);
        $this->consume($billing, 'billing');
        $this->consume($shop, 'shop_app');

        self::assertSame(['acme'], $shop->sendQueryWithRouting('recorded'));
    }

    public function test_output_channel_of_a_unit_event_handler_continues_in_another_handler_of_the_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.placed', endpointId: 'billing.whenOrderPlaced', outputChannelName: 'billing.record')]
            public function when(string $orderId): string
            {
                return $orderId . ':invoiced';
            }

            #[Asynchronous('billing')]
            #[InternalHandler('billing.record', endpointId: 'billing.record.endpoint')]
            public function record(string $invoice): void
            {
                $this->recorded[] = $invoice;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.placed', 'order-1');
        $this->consume($billing, 'billing');

        self::assertSame(['order-1:invoiced'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_output_channel_of_an_application_event_handler_naming_a_command_of_a_unit_reaches_its_handler(): void
    {
        $orders = new class () {
            #[EventHandler('order.placed', endpointId: 'orders.whenOrderPlaced', outputChannelName: 'billing.charge')]
            public function when(string $orderId): string
            {
                return $orderId . ':to-charge';
            }
        };
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.placed', 'order-1');
        $this->consume($billing, 'billing');

        self::assertSame(['order-1:to-charge'], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_header_and_headers_parameters_of_a_unit_handler_receive_the_metadata_sent_with_a_command(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, #[Header('tenant')] string $tenant, #[Headers] array $headers): void
            {
                $this->recorded[] = [$orderId, $tenant, $headers['tenant'] ?? null];
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1', metadata: ['tenant' => 'acme']);
        $this->consume($billing, 'billing');

        self::assertSame([['order-1', 'acme', 'acme']], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_event_metadata_reaches_the_event_handler_of_a_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.placed', endpointId: 'billing.whenOrderPlaced')]
            public function when(string $orderId, #[Header('tenant')] string $tenant): void
            {
                $this->recorded[] = [$orderId, $tenant];
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.placed', 'order-1', metadata: ['tenant' => 'acme']);
        $this->consume($billing, 'billing');

        self::assertSame([['order-1', 'acme']], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_correlation_and_parent_ids_reach_the_handler_of_a_unit(): void
    {
        $orders = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[CommandHandler('orders.checkout')]
            public function checkout(string $orderId, #[Header(MessageHeaders::MESSAGE_ID)] string $messageId, #[Header(MessageHeaders::MESSAGE_CORRELATION_ID)] string $correlationId, CommandBus $commandBus): void
            {
                $this->recorded[] = ['parentId' => $messageId, 'correlationId' => $correlationId];
                $commandBus->sendWithRouting('billing.charge', $orderId);
            }
        };
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, #[Header(MessageHeaders::PARENT_MESSAGE_ID)] string $parentId, #[Header(MessageHeaders::MESSAGE_CORRELATION_ID)] string $correlationId): void
            {
                $this->recorded[] = ['parentId' => $parentId, 'correlationId' => $correlationId];
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.checkout', 'order-1');
        $this->consume($billing, 'billing');

        self::assertCount(1, $billing->sendQueryWithRouting('recorded'));
        self::assertSame($shop->sendQueryWithRouting('recorded'), $billing->sendQueryWithRouting('recorded'));
    }

    public function test_metadata_and_correlation_id_of_a_command_reach_the_application_handler_that_follows_a_unit_handler(): void
    {
        $orders = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[CommandHandler('orders.checkout', outputChannelName: 'orders.charging')]
            public function checkout(string $orderId, #[Header(MessageHeaders::MESSAGE_CORRELATION_ID)] string $correlationId): string
            {
                $this->recorded[] = ['sent', $correlationId];

                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'orders.charging')]
            public function charging(): array
            {
                return ['billing.charge', 'orders.markCharged'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.markCharged', endpointId: 'orders.markCharged.endpoint')]
            public function markCharged(string $receipt, #[Header('tenant')] string $tenant, #[Header(MessageHeaders::MESSAGE_CORRELATION_ID)] string $correlationId): void
            {
                $this->recorded[] = [$receipt, $tenant, $correlationId];
            }
        };
        $handler = new class () {
            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): string
            {
                return 'receipt-' . $orderId;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.checkout', 'order-1', metadata: ['tenant' => 'acme']);
        $this->consume($billing, 'billing');
        $this->consume($shop, 'shop_app');

        $recorded = $shop->sendQueryWithRouting('recorded');
        self::assertSame([['sent', $recorded[0][1]], ['receipt-order-1', 'acme', $recorded[0][1]]], $recorded);
    }

    public function test_metadata_of_the_message_an_application_handler_handles_is_propagated_to_the_command_it_sends_to_a_unit(): void
    {
        $orders = new class () {
            #[CommandHandler('orders.checkout')]
            public function checkout(string $orderId, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('billing.charge', $orderId);
            }
        };
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, #[Header('tenant')] string $tenant): void
            {
                $this->recorded[] = [$orderId, $tenant];
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.checkout', 'order-1', metadata: ['tenant' => 'acme']);
        $this->consume($billing, 'billing');

        self::assertSame([['order-1', 'acme']], $billing->sendQueryWithRouting('recorded'));
    }

    public function test_reference_parameter_of_a_unit_handler_resolves_a_service_of_the_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[QueryHandler('recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, #[Reference] ReceiptNumbering $numbering): void
            {
                $this->recorded[] = $numbering->numberFor($orderId);
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler, new ReceiptNumbering()], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $this->consume($billing, 'billing');

        self::assertSame(['INV/order-1'], $billing->sendQueryWithRouting('recorded'));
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
}

final class ChargeCustomer
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class CustomerChargeRequested
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class CartChange
{
    public function __construct(public readonly string $cartId)
    {
    }
}

#[NamedEvent('cart.checked_out')]
final class CartWasCheckedOut
{
    public function __construct(public readonly string $cartId)
    {
    }
}

#[NamedEvent('cart.abandoned')]
final class CartWasAbandoned
{
    public function __construct(public readonly string $cartId)
    {
    }
}

final class ReceiptNumbering
{
    public function numberFor(string $orderId): string
    {
        return 'INV/' . $orderId;
    }
}

abstract class AbstractCartChange
{
}

final class CustomerWasCharged
{
    public function __construct(public readonly string $orderId, public readonly string $receipt)
    {
    }
}

final class PaymentReceived
{
    public function __construct(public readonly string $orderId, public readonly string $receipt)
    {
    }
}
