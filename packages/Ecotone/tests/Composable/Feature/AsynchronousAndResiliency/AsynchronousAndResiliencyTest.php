<?php

declare(strict_types=1);

namespace Test\Ecotone\Composable\Feature\AsynchronousAndResiliency;

use Attribute;
use DateTimeImmutable;
use Ecotone\Api\Attribute\AddHeader;
use Ecotone\Api\Attribute\After;
use Ecotone\Api\Attribute\Around;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\Before;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\ErrorChannel;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InstantRetry;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\Presend;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Interceptor\MethodInvocation;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class AsynchronousAndResiliencyTest extends TestCase
{
    private const NOW = '2026-03-01 12:00:00';

    public function test_interceptors_of_a_unit_handler_run_once_when_its_message_arrives_from_the_application(): void
    {
        $audit = $this->auditInterceptors();
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler, $audit], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-1'], $handler->charged);
        self::assertSame(['before', 'around', 'after'], $audit->calls);
    }

    public function test_interceptors_of_an_asynchronous_application_handler_run_once_when_the_result_of_a_unit_arrives(): void
    {
        $audit = $this->auditInterceptors();
        $orders = $this->payingApplication();
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], $channels);
        $shop = $this->application([$orders, $audit], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.pay', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-1'], $orders->stored);
        self::assertSame(['before', 'around', 'after'], $audit->calls);
    }

    public function test_command_and_event_dispatched_inside_a_unit_are_each_handled_once_with_their_interceptors_run_once(): void
    {
        $audit = $this->auditInterceptors();
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, CommandBus $commandBus, EventBus $eventBus): void
            {
                $commandBus->sendWithRouting('billing.issueInvoice', $orderId);
                $eventBus->publishWithRouting('payment.was_charged', $orderId);
            }

            #[Audited]
            #[Asynchronous('billing')]
            #[CommandHandler('billing.issueInvoice', endpointId: 'billing.issueInvoice.endpoint')]
            public function issueInvoice(string $orderId): string
            {
                $this->handled[] = "invoice:{$orderId}";

                return $orderId;
            }

            #[Audited]
            #[Asynchronous('billing_receipts')]
            #[EventHandler('payment.was_charged', endpointId: 'billing.whenPaymentWasCharged')]
            public function receipt(string $orderId): string
            {
                $this->handled[] = "receipt:{$orderId}";

                return $orderId;
            }
        };
        $channels = $this->channelsOf(['billing', 'billing_receipts']);
        $billing = $this->unit('billing', [$handler, $audit], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $billing->run('billing_receipts', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $billing->run('billing_receipts', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['invoice:order-1', 'receipt:order-1'], $handler->handled);
        self::assertSame(['before', 'around', 'after', 'before', 'around', 'after'], $audit->calls);
    }

    public function test_asynchronous_event_handler_of_the_application_sends_a_command_to_the_unit_owning_it(): void
    {
        $storefront = new class () {
            #[Asynchronous('shop_app')]
            #[EventHandler('cart.checked_out', endpointId: 'storefront.whenCartCheckedOut')]
            public function charge(string $cartId, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('billing.charge', $cartId);
            }
        };
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('cart.checked_out', 'cart-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $handler->charged);

        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['cart-1'], $handler->charged);
    }

    public function test_delivery_delay_given_by_the_application_delays_the_handling_in_the_unit(): void
    {
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1', metadata: [MessageHeaders::DELIVERY_DELAY => 60000]);
        $billing->advanceTimeBy(Duration::seconds(59))->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
        self::assertSame([], $handler->charged);

        $billing->advanceTimeBy(Duration::seconds(1))->run('billing', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['order-1'], $handler->charged);
    }

    public function test_delayed_attribute_on_a_unit_handler_delays_a_command_sent_by_the_application(): void
    {
        $handler = new class () {
            public array $charged = [];

            #[Asynchronous('billing')]
            #[Delayed(seconds: 30)]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->charged[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->advanceTimeBy(Duration::seconds(29))->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $handler->charged);

        $billing->advanceTimeBy(Duration::seconds(1))->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-1'], $handler->charged);
    }

    public function test_priority_and_time_to_live_given_by_the_application_travel_on_the_message_sent_to_the_queue_of_the_unit(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1', metadata: [MessageHeaders::PRIORITY => 7, MessageHeaders::TIME_TO_LIVE => 30000]);
        $wire = $shop->popRecordedMessagesFrom('billing')[0];

        self::assertSame(7, $wire->getHeaders()->get(MessageHeaders::PRIORITY));
        self::assertSame(30000, $wire->getHeaders()->get(MessageHeaders::TIME_TO_LIVE));
        self::assertSame('billing.charge', $wire->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
    }

    public function test_delayed_attribute_on_the_application_handler_that_follows_a_unit_handler_delays_the_result_of_the_unit(): void
    {
        $orders = new class () {
            public array $stored = [];

            #[CommandHandler('orders.pay', outputChannelName: 'orders.payment')]
            public function pay(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'orders.payment')]
            public function payment(): array
            {
                return ['billing.charge', 'orders.store'];
            }

            #[Asynchronous('shop_app')]
            #[Delayed(seconds: 30)]
            #[InternalHandler('orders.store', endpointId: 'orders.store.endpoint')]
            public function store(string $orderId): void
            {
                $this->stored[] = $orderId;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.pay', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->advanceTimeBy(Duration::seconds(29))->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $orders->stored);

        $shop->advanceTimeBy(Duration::seconds(1))->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-1'], $orders->stored);
    }

    public function test_header_added_by_an_attribute_of_a_unit_handler_is_given_to_a_command_sent_by_the_application(): void
    {
        $handler = new class () {
            public array $charged = [];

            #[Asynchronous('billing')]
            #[AddHeader('ledger', 'main')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, #[Header('ledger')] string $ledger): void
            {
                $this->charged[] = "{$orderId}:{$ledger}";
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-1:main'], $handler->charged);
    }

    public function test_failure_of_a_unit_handler_surfaces_on_the_consumer_of_the_unit_and_keeps_the_message_queued(): void
    {
        $handler = $this->chargingHandler(failuresBeforeSuccess: 1);
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);
        $shop->sendCommandWithRouting('billing.charge', 'order-1');

        $failure = null;
        try {
            $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
        } catch (Throwable $exception) {
            $failure = $exception->getMessage();
        }

        self::assertStringContainsString('payment-gateway-down', (string) $failure);
        self::assertSame([], $handler->charged);

        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['order-1'], $handler->charged);
        self::assertSame(2, $handler->attempts);
    }

    public function test_failure_of_the_application_handler_that_follows_a_unit_handler_surfaces_on_the_consumer_of_the_application_and_keeps_the_message_queued(): void
    {
        $orders = $this->payingApplication(failuresBeforeSuccess: 1);
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);
        $shop->sendCommandWithRouting('orders.pay', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());

        $failure = null;
        try {
            $shop->run('shop_app', ExecutionPollingMetadata::createWithTestingSetup());
        } catch (Throwable $exception) {
            $failure = $exception->getMessage();
        }

        self::assertStringContainsString('storage-down', (string) $failure);
        self::assertSame([], $orders->stored);

        $shop->run('shop_app', ExecutionPollingMetadata::createWithTestingSetup());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithTestingSetup());
        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(['order-1'], $orders->stored);
        self::assertSame(2, $orders->attempts);
        self::assertSame(['order-1'], $handler->charged);
    }

    public function test_failing_unit_handler_is_retried_then_dead_lettered(): void
    {
        $handler = $this->chargingHandler(failuresBeforeSuccess: PHP_INT_MAX);
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels, $this->deadLetterAfterRetries(2), 'errorChannel');
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetters = $billing->popRecordedMessagesFrom('deadLetter');

        self::assertSame(3, $handler->attempts);
        self::assertCount(1, $deadLetters);
        self::assertSame('order-1', $deadLetters[0]->getPayload());
    }

    public function test_failing_application_handler_that_follows_a_unit_handler_is_retried_then_dead_lettered(): void
    {
        $orders = $this->payingApplication(failuresBeforeSuccess: PHP_INT_MAX);
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)], $this->deadLetterAfterRetries(2), 'errorChannel');

        $shop->sendCommandWithRouting('orders.pay', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $deadLetters = $shop->popRecordedMessagesFrom('deadLetter');

        self::assertSame(3, $orders->attempts);
        self::assertSame(['order-1'], $handler->charged);
        self::assertCount(1, $deadLetters);
        self::assertSame('order-1', $deadLetters[0]->getPayload());
    }

    public function test_dead_lettered_message_of_a_unit_put_back_on_its_queue_is_handled(): void
    {
        $handler = $this->chargingHandler(failuresBeforeSuccess: 3);
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels, $this->deadLetterAfterRetries(2), 'errorChannel');
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);
        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetter = $billing->popRecordedMessagesFrom('deadLetter')[0];

        $billing->sendDirectToChannel('billing', $deadLetter->getPayload(), $deadLetter->getHeaders()->headers());
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));

        self::assertSame(['order-1'], $handler->charged);
        self::assertSame(4, $handler->attempts);
        self::assertSame([], $billing->popRecordedMessagesFrom('deadLetter'));
    }

    public function test_dead_lettered_message_of_the_application_put_back_on_its_queue_is_handled(): void
    {
        $orders = $this->payingApplication(failuresBeforeSuccess: 3);
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)], $this->deadLetterAfterRetries(2), 'errorChannel');
        $shop->sendCommandWithRouting('orders.pay', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetter = $shop->popRecordedMessagesFrom('deadLetter')[0];

        $shop->sendDirectToChannel('shop_app', $deadLetter->getPayload(), $deadLetter->getHeaders()->headers());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));

        self::assertSame(['order-1'], $orders->stored);
        self::assertSame(4, $orders->attempts);
        self::assertSame([], $shop->popRecordedMessagesFrom('deadLetter'));
    }

    public function test_instant_retries_of_asynchronous_endpoints_apply_to_a_unit_handler(): void
    {
        $handler = $this->chargingHandler(failuresBeforeSuccess: 1);
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels, [InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 2)]);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(2, $handler->attempts);
        self::assertSame(['order-1'], $handler->charged);
    }

    public function test_instant_retries_of_asynchronous_endpoints_apply_to_the_application_handler_that_follows_a_unit_handler(): void
    {
        $orders = $this->payingApplication(failuresBeforeSuccess: 1);
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)], [InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 2)]);

        $shop->sendCommandWithRouting('orders.pay', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithTestingSetup());
        $shop->run('shop_app', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(2, $orders->attempts);
        self::assertSame(['order-1'], $orders->stored);
    }

    public function test_instant_retry_attribute_on_a_unit_handler_is_refused(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[InstantRetry(retryTimes: 2)]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('InstantRetry attribute can only be used on Inbound Channel Adapter methods');

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_message_a_unit_rejects_as_handler_not_exported_goes_straight_to_the_dead_letter_channel_and_is_not_redelivered(): void
    {
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels, $this->deadLetterAfterRetries(2, millisecondsBetweenRetries: 60000), 'errorChannel');

        $this->deliver($channels['billing'], 'billing.refund');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetters = $billing->popRecordedMessagesFrom('deadLetter');
        $billing->advanceTimeBy(Duration::seconds(600))->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));

        self::assertSame(0, $handler->attempts);
        self::assertCount(1, $deadLetters);
        self::assertSame('billing.refund', $deadLetters[0]->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
        self::assertSame([], $billing->popRecordedMessagesFrom('deadLetter'));
    }

    public function test_message_a_unit_rejects_as_malformed_slip_goes_straight_to_the_dead_letter_channel_and_is_not_redelivered(): void
    {
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels, $this->deadLetterAfterRetries(2, millisecondsBetweenRetries: 60000), 'errorChannel');

        $this->deliver($channels['billing'], 'billing.charge,');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetters = $billing->popRecordedMessagesFrom('deadLetter');
        $billing->advanceTimeBy(Duration::seconds(600))->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));

        self::assertSame(0, $handler->attempts);
        self::assertCount(1, $deadLetters);
        self::assertSame('billing.charge,', $deadLetters[0]->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
        self::assertSame([], $billing->popRecordedMessagesFrom('deadLetter'));
    }

    public function test_result_a_unit_sends_to_the_application_carries_no_header_of_the_unit_own_delivery(): void
    {
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], $channels);
        $shop = $this->application([$this->payingApplication()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.pay', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $wire = $billing->popRecordedMessagesFrom('shop_app')[0];

        self::assertSame([], array_values(array_filter(array_keys($wire->getHeaders()->headers()), static fn (string $name): bool => str_starts_with($name, 'ecotone_composable'))));
    }

    public function test_presend_interceptor_of_a_unit_handler_runs_for_a_command_of_the_application(): void
    {
        $handler = new class () {
            public array $calls = [];

            #[AuditedBeforeItIsQueued]
            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->calls[] = "charge:{$orderId}";
            }

            #[Presend(pointcut: AuditedBeforeItIsQueued::class)]
            public function audit(): void
            {
                $this->calls[] = 'audit';
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['audit', 'charge:order-1'], $handler->calls);
    }

    public function test_message_a_unit_rejects_as_unknown_word_goes_straight_to_the_dead_letter_channel_and_is_not_redelivered(): void
    {
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels, $this->deadLetterAfterRetries(2, millisecondsBetweenRetries: 60000), 'errorChannel');

        $this->deliver($channels['billing'], 'billing.charge,shop_app,orders.store');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetters = $billing->popRecordedMessagesFrom('deadLetter');
        $billing->advanceTimeBy(Duration::seconds(600))->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));

        self::assertSame(0, $handler->attempts);
        self::assertCount(1, $deadLetters);
        self::assertSame('billing.charge,shop_app,orders.store', $deadLetters[0]->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
        self::assertSame([], $billing->popRecordedMessagesFrom('deadLetter'));
    }

    public function test_message_the_application_rejects_goes_straight_to_the_dead_letter_channel_and_is_not_redelivered(): void
    {
        $orders = $this->payingApplication();
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)], $this->deadLetterAfterRetries(2, millisecondsBetweenRetries: 60000), 'errorChannel');

        $this->deliver($channels['shop_app'], 'orders.pay');
        $shop->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetters = $shop->popRecordedMessagesFrom('deadLetter');
        $shop->advanceTimeBy(Duration::seconds(600))->run('shop_app', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));

        self::assertSame(0, $orders->attempts);
        self::assertSame([], $shop->popRecordedMessagesFrom('billing'));
        self::assertCount(1, $deadLetters);
        self::assertSame('orders.pay', $deadLetters[0]->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
        self::assertSame([], $shop->popRecordedMessagesFrom('deadLetter'));
    }

    public function test_event_for_two_handlers_of_one_unit_travels_as_two_messages_with_their_own_ids(): void
    {
        $handler = new class () {
            #[Asynchronous('billing')]
            #[EventHandler('order.was_placed', endpointId: 'billing.reserveCredit')]
            public function reserveCredit(string $orderId): void
            {
            }

            #[Asynchronous('billing')]
            #[EventHandler('order.was_placed', endpointId: 'billing.issueInvoice')]
            public function issueInvoice(string $orderId): void
            {
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.was_placed', 'order-1');
        $sent = $shop->popRecordedMessagesFrom('billing');

        self::assertCount(2, $sent);
        self::assertNotSame($sent[0]->getHeaders()->getMessageId(), $sent[1]->getHeaders()->getMessageId());
        self::assertEqualsCanonicalizing(
            ['billing.reserveCredit', 'billing.issueInvoice'],
            [$sent[0]->getHeaders()->get(MessageHeaders::ROUTING_SLIP), $sent[1]->getHeaders()->get(MessageHeaders::ROUTING_SLIP)]
        );
    }

    public function test_command_bus_interceptor_of_the_application_runs_once_and_the_headers_it_adds_reach_the_unit_handler(): void
    {
        $tenancy = new class () {
            public int $calls = 0;

            #[Before(pointcut: CommandBus::class, changeHeaders: true)]
            public function tenant(): array
            {
                $this->calls++;

                return ['tenant' => 'acme'];
            }
        };
        $handler = new class () {
            public array $charged = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, #[Header('tenant')] string $tenant): void
            {
                $this->charged[] = "{$orderId}:{$tenant}";
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$tenancy], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(1, $tenancy->calls);
        self::assertSame(['order-1:acme'], $handler->charged);
    }

    public function test_consumer_of_a_unit_run_until_no_messages_are_left_handles_everything_queued(): void
    {
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $shop->sendCommandWithRouting('billing.charge', 'order-2');
        $shop->sendCommandWithRouting('billing.charge', 'order-3');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['order-1', 'order-2', 'order-3'], $handler->charged);
    }

    public function test_handled_message_limit_of_a_unit_counts_both_reads_of_a_message_from_the_application(): void
    {
        $handler = $this->chargingHandler();
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels, [PollingMetadata::create('billing')->withHandledMessageLimit(3)]);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $shop->sendCommandWithRouting('billing.charge', 'order-2');
        $billing->run('billing');

        self::assertSame(['order-1'], $handler->charged);
    }

    public function test_error_channel_on_the_polling_metadata_of_the_queue_of_a_unit_receives_the_failure_of_its_handler(): void
    {
        $handler = $this->chargingHandler(failuresBeforeSuccess: PHP_INT_MAX);
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels, [
            ...$this->deadLetterAfterRetries(1),
            PollingMetadata::create('billing')->withErrorChannelName('errorChannel')->withFinishWhenNoMessages(true),
        ]);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing');
        $deadLetters = $billing->popRecordedMessagesFrom('deadLetter');

        self::assertSame(2, $handler->attempts);
        self::assertCount(1, $deadLetters);
    }

    public function test_error_channel_of_the_asynchronous_execution_of_a_unit_handler_receives_its_failure(): void
    {
        $handler = new class () {
            public int $attempts = 0;

            #[Asynchronous('billing', asynchronousExecution: [new ErrorChannel('billingErrors')])]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->attempts++;

                throw new RuntimeException('payment-gateway-down');
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels, [
            ErrorHandlerConfiguration::createWithDeadLetterChannel('billingErrors', RetryTemplateBuilder::fixedBackOff(0)->maxRetries(1), 'deadLetter'),
            InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
            SimpleMessageChannelBuilder::createQueueChannel('deadLetter'),
        ]);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $billing->run('billing', ExecutionPollingMetadata::createWithFinishWhenNoMessages()->withStopOnError(false));
        $deadLetters = $billing->popRecordedMessagesFrom('deadLetter');

        self::assertSame(2, $handler->attempts);
        self::assertCount(1, $deadLetters);
    }

    public function test_result_of_a_unit_is_not_sent_towards_an_application_handler_asynchronous_on_two_channels(): void
    {
        $orders = new class () {
            #[CommandHandler('orders.pay', outputChannelName: 'orders.payment')]
            public function pay(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'orders.payment')]
            public function payment(): array
            {
                return ['billing.charge', 'orders.store'];
            }

            #[Asynchronous(['shop_outbox', 'shop_app'])]
            #[InternalHandler('orders.store', endpointId: 'orders.store.endpoint')]
            public function store(string $orderId): void
            {
            }
        };
        $channels = $this->channelsOf(['shop_outbox', 'shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], [$channels['billing'], $channels['shop_app']]);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $this->expectExceptionMessage("Message was not sent to handler `billing.charge` of composable unit `billing`: after it the message has to visit `orders.store`, which it cannot be sent back to, because `orders.store` is #[Asynchronous] on shop_outbox, shop_app, and a handler a unit returns a result to sits on exactly one queue. Name one queue channel on that handler, for example #[Asynchronous('shop_app')] on a queue channel of the transport the units are on, or end the flow in the unit and continue from an event or command this application handles.");

        $shop->sendCommandWithRouting('orders.pay', 'order-1');
    }

    public function test_result_of_a_unit_is_not_sent_towards_an_application_handler_on_a_channel_the_participants_of_a_service_do_not_exchange_messages_over(): void
    {
        $orders = new class () {
            #[CommandHandler('orders.pay', outputChannelName: 'orders.payment')]
            public function pay(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'orders.payment')]
            public function payment(): array
            {
                return ['billing.charge', 'orders.store'];
            }

            #[Asynchronous('shop_balanced')]
            #[InternalHandler('orders.store', endpointId: 'orders.store.endpoint')]
            public function store(string $orderId): void
            {
            }
        };
        $channels = $this->channelsOf(['shop_a', 'shop_b', 'billing']);
        $billing = $this->unit('billing', [$this->chargingHandler()], [$channels['billing']]);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)], [DynamicMessageChannelBuilder::createRoundRobin('shop_balanced', ['shop_a', 'shop_b'])]);

        $this->expectExceptionMessage('Message was not sent to handler `billing.charge` of composable unit `billing`: after it the message has to visit `orders.store`, which it cannot be sent back to, because `orders.store` is #[Asynchronous] on `shop_balanced`, registered with ' . DynamicMessageChannelBuilder::class . ", which is not a queue channel separate applications can share: the participants of a service meet on a message broker or a database each of them connects to, so a unit has no queue to send to. Register the channel as a queue channel of the transport the units are on, for example AmqpBackedMessageChannelBuilder::create('shop_balanced'), or SimpleMessageChannelBuilder::createQueueChannel('shop_balanced') in tests, or end the flow in the unit and continue from an event or command this application handles.");

        $shop->sendCommandWithRouting('orders.pay', 'order-1');
    }

    private function chargingHandler(int $failuresBeforeSuccess = 0): object
    {
        return new class ($failuresBeforeSuccess) {
            public array $charged = [];
            public int $attempts = 0;

            public function __construct(private int $failuresBeforeSuccess)
            {
            }

            #[Audited]
            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): string
            {
                $this->attempts++;
                if ($this->attempts <= $this->failuresBeforeSuccess) {
                    throw new RuntimeException('payment-gateway-down');
                }
                $this->charged[] = $orderId;

                return $orderId;
            }
        };
    }

    private function payingApplication(int $failuresBeforeSuccess = 0): object
    {
        return new class ($failuresBeforeSuccess) {
            public array $stored = [];
            public int $attempts = 0;

            public function __construct(private int $failuresBeforeSuccess)
            {
            }

            #[CommandHandler('orders.pay', outputChannelName: 'orders.payment')]
            public function pay(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'orders.payment')]
            public function payment(): array
            {
                return ['billing.charge', 'orders.store'];
            }

            #[Audited]
            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.store', endpointId: 'orders.store.endpoint')]
            public function store(string $orderId): string
            {
                $this->attempts++;
                if ($this->attempts <= $this->failuresBeforeSuccess) {
                    throw new RuntimeException('storage-down');
                }
                $this->stored[] = $orderId;

                return $orderId;
            }
        };
    }

    private function auditInterceptors(): object
    {
        return new class () {
            public array $calls = [];

            #[Before(pointcut: Audited::class)]
            public function before(): void
            {
                $this->calls[] = 'before';
            }

            #[Around(pointcut: Audited::class)]
            public function around(MethodInvocation $invocation): mixed
            {
                $this->calls[] = 'around';

                return $invocation->proceed();
            }

            #[After(pointcut: Audited::class)]
            public function after(): void
            {
                $this->calls[] = 'after';
            }
        };
    }

    /**
     * @return list<object>
     */
    private function deadLetterAfterRetries(int $retries, int $millisecondsBetweenRetries = 0): array
    {
        return [
            ErrorHandlerConfiguration::createWithDeadLetterChannel('errorChannel', RetryTemplateBuilder::fixedBackOff($millisecondsBetweenRetries)->maxRetries($retries), 'deadLetter'),
            InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false),
            SimpleMessageChannelBuilder::createQueueChannel('deadLetter'),
        ];
    }

    private function deliver(MessageChannelBuilder $queue, string $routingSlip): void
    {
        $this->sendFromOutside($queue, 'order-1', [MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN, MessageHeaders::ROUTING_SLIP => $routingSlip]);
    }

    /**
     * @param list<object> $handlers
     * @param array<int|string, MessageChannelBuilder> $channels
     * @param list<object> $extensionObjects
     */
    private function unit(string $name, array $handlers, array $channels, array $extensionObjects = [], ?string $errorChannel = null): FlowTestSupport
    {
        return EcotoneLite::composableUnitFlowTesting(
            $name,
            array_map(static fn (object $handler): string => $handler::class, $handlers),
            $handlers,
            extensionObjects: [$this->serviceConfiguration($errorChannel), ...array_values($channels), ...$extensionObjects],
            enabledModules: [],
            testConfiguration: $this->spyingOn([...array_values($channels), ...$extensionObjects]),
            initialTime: new DateTimeImmutable(self::NOW),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    /**
     * @param list<object> $handlers
     * @param array<int|string, MessageChannelBuilder> $channels
     * @param list<ComposableUnit> $units
     * @param list<object> $extensionObjects
     */
    private function application(array $handlers, array $channels, array $units, array $extensionObjects = [], ?string $errorChannel = null): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            array_map(static fn (object $handler): string => $handler::class, $handlers),
            $handlers,
            extensionObjects: [$this->serviceConfiguration($errorChannel), ...array_values($channels), ...$units, ...$extensionObjects],
            enabledModules: [],
            testConfiguration: $this->spyingOn([...array_values($channels), ...$extensionObjects]),
            initialTime: new DateTimeImmutable(self::NOW),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    private function serviceConfiguration(?string $errorChannel): ServiceConfiguration
    {
        $serviceConfiguration = ServiceConfiguration::createWithDefaults()->withServiceName('shop');

        return $errorChannel === null ? $serviceConfiguration : $serviceConfiguration->withDefaultErrorChannel($errorChannel);
    }

    /**
     * @param list<object> $extensionObjects
     */
    private function spyingOn(array $extensionObjects): TestConfiguration
    {
        $testConfiguration = TestConfiguration::createWithDefaults();
        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof MessageChannelBuilder && $extensionObject->isPollable()) {
                $testConfiguration = $testConfiguration->withSpyOnChannel($extensionObject->getMessageChannelName());
            }
        }

        return $testConfiguration;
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

#[Attribute(Attribute::TARGET_METHOD)]
final class Audited
{
}

#[Attribute(Attribute::TARGET_METHOD)]
final class AuditedBeforeItIsQueued
{
}
