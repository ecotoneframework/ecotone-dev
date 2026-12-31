<?php

declare(strict_types=1);

namespace Test\Ecotone\Composable\Feature\GatewaysConversionAndCoexistence;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\BusinessMethod;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MediaTypeConverter;
use Ecotone\Api\Attribute\NamedEvent;
use Ecotone\Api\Attribute\Orchestrator;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Router;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\Attribute\Scheduled;
use Ecotone\Api\Attribute\Transformer;
use Ecotone\Api\Composable\ComposableUnit;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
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
final class GatewaysConversionAndCoexistenceTest extends TestCase
{
    private const ACKNOWLEDGE_CALLBACK_OF_THE_TEST_QUEUE = 'ecotone_in_memory_queue_consumer_acknowledge';
    private const FRAMEWORK_INTERNAL_HEADERS = [
        MessageHeaders::TYPE_ID,
        MessageHeaders::REPLY_CHANNEL,
        MessageHeaders::ERROR_CHANNEL,
        MessageHeaders::POLLED_CHANNEL_NAME,
        MessageHeaders::CONSUMER_POLLING_METADATA,
        MessageHeaders::INBOUND_REQUEST_CHANNEL,
        MessageHeaders::REPLY_CONTENT_TYPE,
        'ecotone.modelling.bus.command_by_name',
        'ecotone.modelling.bus.event_by_name',
        'ecotone.modelling.bus.query_by_name',
        'ecotone_modelling_bus_routing_key',
        'ecotone.messaging.entrypoint',
        'aggregate.id',
        'ecotone.modelling.aggregate.id',
        'ecotone_modelling_aggregate_called_instance',
        'ecotone_modelling_aggregate_called_class',
        'ecotone_modelling_aggregate_counter_captured_at_load',
        'ecotone_modelling_aggregate_recorded_events',
        'ecotone_modelling_aggregate_target_version',
        'ecotone_modelling_aggregate_null_execution_result',
    ];

    public function test_array_command_of_the_application_crosses_a_json_channel_and_arrives_as_an_array_in_the_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.record', endpointId: 'billing.record.endpoint')]
            public function record(array $command): void
            {
                $this->recorded[] = $command;
            }

            #[QueryHandler('billing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = ['billing' => $this->jsonQueue('billing')];
        $billing = $this->unit('billing', [$handler, $this->jsonConverter()], $channels);
        $shop = $this->application([$this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.record', ['orderId' => 'order-1', 'amount' => 100]);
        $this->consume($billing, 'billing');

        self::assertSame([['orderId' => 'order-1', 'amount' => 100]], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_array_sent_to_a_unit_without_a_converter_to_json_is_refused_at_the_sender(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->recordingChargeHandler()], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $this->expectExceptionMessage('Message was not sent to queue `billing`: its payload is array<string,string> and no converter turns that into application/json. A payload crosses between the participants of a service in a language-neutral media type, never PHP-serialized. Install ecotone/jms-converter, or register a #[MediaTypeConverter] for application/json, or send the payload as a string together with its media type.');

        $shop->sendCommandWithRouting('billing.charge', ['orderId' => 'order-1']);
    }

    public function test_string_command_sent_without_a_media_type_reaches_the_unit_as_text_plain(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $body, #[Header(MessageHeaders::CONTENT_TYPE)] string $contentType): void
            {
                $this->recorded[] = [$body, $contentType];
            }

            #[QueryHandler('billing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = ['billing' => $this->jsonQueue('billing')];
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1');
        $this->consume($billing, 'billing');

        self::assertSame([['order-1', MediaType::TEXT_PLAIN]], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_command_object_of_the_application_reaches_an_aggregate_of_a_unit_as_the_command_class_of_the_aggregate(): void
    {
        $channels = ['billing' => $this->jsonQueue('billing')];
        $billing = $this->unit('billing', [$this->billingAccount(), $this->jsonConverter()], $channels);
        $shop = $this->application([$this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.openAccount', new StorefrontOpenAccount('account-1'));
        $shop->sendCommandWithRouting('billing.deposit', new StorefrontDeposit('account-1', 50));
        $this->consume($billing, 'billing');

        self::assertSame(50, $billing->getAggregate($this->billingAccount(), 'account-1')->balance());
    }

    public function test_result_object_of_a_unit_handler_returns_to_the_application_as_json_without_a_type_header(): void
    {
        $storefront = new class () {
            private array $shown = [];

            #[CommandHandler('storefront.quote', outputChannelName: 'storefront.quoting')]
            public function quote(string $amount): StorefrontQuoteRequest
            {
                return new StorefrontQuoteRequest((int) $amount);
            }

            #[Orchestrator(inputChannelName: 'storefront.quoting')]
            public function quoting(): array
            {
                return ['pricing.quote', 'storefront.showQuote'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('storefront.showQuote', endpointId: 'storefront.showQuote.endpoint')]
            public function show(StorefrontQuote $quote): void
            {
                $this->shown[] = $quote->amount;
            }

            #[QueryHandler('storefront.shown')]
            public function shown(): array
            {
                return $this->shown;
            }
        };
        $handler = new class () {
            #[Asynchronous('pricing')]
            #[CommandHandler('pricing.quote', endpointId: 'pricing.quote.endpoint')]
            public function quote(PricingQuoteRequest $request): PricingQuote
            {
                return new PricingQuote($request->amount * 2);
            }
        };
        $channels = $this->channelsOf(['shop_app', 'pricing']);
        $pricing = $this->unit('pricing', [$handler, $this->jsonConverter()], $channels);
        $shop = $this->application([$storefront, $this->jsonConverter()], $channels, [$this->configurationOf($pricing)]);

        $shop->sendCommandWithRouting('storefront.quote', '100');
        $this->consume($pricing, 'pricing');
        $wire = $pricing->popRecordedMessagesFrom('shop_app')[0];
        $this->consume($shop, 'shop_app');

        self::assertSame('{"amount":200}', $wire->getPayload());
        self::assertSame(MediaType::APPLICATION_JSON, $wire->getHeaders()->get(MessageHeaders::CONTENT_TYPE));
        self::assertSame('storefront.showQuote', $wire->getHeaders()->get(MessageHeaders::ROUTING_SLIP));
        self::assertArrayNotHasKey(MessageHeaders::TYPE_ID, $wire->getHeaders()->headers());
        self::assertSame([200], $shop->sendQueryWithRouting('storefront.shown'));
    }

    public function test_type_header_given_with_a_command_of_the_application_does_not_reach_the_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, #[Headers] array $headers): void
            {
                $this->recorded[] = [$orderId, $headers['tenant'], array_key_exists(MessageHeaders::TYPE_ID, $headers)];
            }

            #[QueryHandler('billing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1', MediaType::TEXT_PLAIN, [MessageHeaders::TYPE_ID => StorefrontQuoteRequest::class, 'tenant' => 'acme']);
        $this->consume($billing, 'billing');

        self::assertSame([['order-1', 'acme', false]], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_business_method_of_the_application_sends_to_a_command_handler_of_a_unit(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->recordingChargeHandler()], $channels);
        $shop = $this->application([BillingGateway::class], $channels, [$this->configurationOf($billing)]);

        $shop->getGateway(BillingGateway::class)->charge('order-1');
        self::assertSame([], $billing->sendQueryWithRouting('billing.recorded'));

        $this->consume($billing, 'billing');

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_business_method_of_the_application_sends_to_an_internal_handler_of_a_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[Asynchronous('pricing')]
            #[InternalHandler('pricing.record', endpointId: 'pricing.record.endpoint')]
            public function record(string $amount): void
            {
                $this->recorded[] = $amount;
            }

            #[QueryHandler('pricing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['pricing']);
        $pricing = $this->unit('pricing', [$handler], $channels);
        $shop = $this->application([PricingGateway::class], $channels, [$this->configurationOf($pricing)]);

        $shop->getGateway(PricingGateway::class)->record('100');
        $this->consume($pricing, 'pricing');

        self::assertSame(['100'], $pricing->sendQueryWithRouting('pricing.recorded'));
    }

    public function test_business_method_of_the_application_with_a_nullable_return_type_returns_null_without_waiting_for_the_unit(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->quotingHandler()], $channels);
        $shop = $this->application([BillingNullableQuoteGateway::class], $channels, [$this->configurationOf($billing)]);

        $reply = $shop->getGateway(BillingNullableQuoteGateway::class)->quote('order-1');
        self::assertSame([], $billing->sendQueryWithRouting('billing.quoted'));

        $this->consume($billing, 'billing');

        self::assertNull($reply);
        self::assertSame(['order-1'], $billing->sendQueryWithRouting('billing.quoted'));
    }

    public function test_business_method_of_the_application_expecting_a_reply_from_a_handler_of_a_unit_is_refused(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->quotingHandler()], $channels);

        $this->expectExceptionMessage('Gateway method ' . BillingQuoteGateway::class . '::quote sends to `billing.quote`, a handler of composable unit `billing`, and it declares a return value. Communication between the participants of a service is asynchronous, so the caller never receives a reply. Declare the method as void, or as nullable to always receive null, or continue with the result in a handler of this application: an #[Orchestrator] returning `billing.quote` followed by that handler.');

        $this->application([BillingQuoteGateway::class], $channels, [$this->configurationOf($billing)]);
    }

    public function test_business_method_of_a_unit_naming_a_command_handler_of_the_unit_is_handled_through_the_queue_of_the_unit(): void
    {
        $billing = $this->unit('billing', [$this->recordingChargeHandler(), BillingGateway::class], $this->channelsOf(['billing']));

        $billing->getGateway(BillingGateway::class)->charge('order-1');
        self::assertSame([], $billing->sendQueryWithRouting('billing.recorded'));

        $this->consume($billing, 'billing');

        self::assertSame(['order-1'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_business_method_of_a_unit_naming_an_internal_handler_of_the_unit_is_handled_through_the_queue_of_the_unit(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[Asynchronous('pricing')]
            #[InternalHandler('pricing.record', endpointId: 'pricing.record.endpoint')]
            public function record(string $amount): void
            {
                $this->recorded[] = $amount;
            }

            #[QueryHandler('pricing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $pricing = $this->unit('pricing', [$handler, PricingGateway::class], $this->channelsOf(['pricing']));

        $pricing->getGateway(PricingGateway::class)->record('100');
        self::assertSame([], $pricing->sendQueryWithRouting('pricing.recorded'));

        $this->consume($pricing, 'pricing');

        self::assertSame(['100'], $pricing->sendQueryWithRouting('pricing.recorded'));
    }

    public function test_business_method_of_a_unit_naming_a_handler_outside_the_unit_is_refused(): void
    {
        $this->expectExceptionMessage(PricingGateway::class . "::record of composable unit `billing` sends to `pricing.record`, and this unit has no handler and no message channel of that name, so the message would be lost. When `pricing.record` is a handler of the service application or of another unit: a unit starts nothing outside itself, it returns a result, which follows the routing slip the service application wrote. Remove the output channel and return the result from the handler; in the service application, continue with it in an #[Orchestrator] returning the handler of this unit followed by `pricing.record`. To send a command to the service application from here, expose its handler there with ExposedCommandHandler and pass the printed output to ApplicationCommands in this unit. When `pricing.record` is a step of this unit, add the handler to the classes passed to EcotoneLite::composableUnit(), for example #[Asynchronous('billing')] #[InternalHandler('pricing.record')].");

        $this->unit('billing', [$this->recordingChargeHandler(), PricingGateway::class], $this->channelsOf(['billing']));
    }

    public function test_business_method_of_a_unit_naming_the_queue_of_another_participant_of_the_service_is_refused(): void
    {
        $this->expectExceptionMessage('Composable unit `billing` sends to `shop_app` from an outputChannelName, a gateway or a scheduled method, and `shop_app` is the queue of another participant of the service. A unit starts nothing outside itself: it returns a result, which follows the routing slip the service application wrote. Remove the output channel and return the result from the handler; in the service application, continue with it in an #[Orchestrator] returning the handler of this unit followed by a handler of the application.');

        $this->unit('billing', [$this->recordingChargeHandler(), ApplicationQueueGateway::class], $this->channelsOf(['billing', 'shop_app']));
    }

    public function test_scheduled_method_of_the_application_delivers_its_result_to_a_handler_of_a_unit(): void
    {
        $ticker = new class () {
            #[Scheduled('billing.charge', endpointId: 'shop.ticker')]
            public function tick(): string
            {
                return 'tick';
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->recordingChargeHandler()], $channels);
        $shop = $this->application([$ticker], $channels, [$this->configurationOf($billing)]);

        $shop->run('shop.ticker', ExecutionPollingMetadata::createWithTestingSetup());
        $this->consume($billing, 'billing');

        self::assertSame(['tick'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_scheduled_method_of_a_unit_delivers_its_result_to_a_handler_of_the_unit_through_its_queue(): void
    {
        $ticker = new class () {
            #[Scheduled('billing.charge', endpointId: 'billing.ticker')]
            public function tick(): string
            {
                return 'tick';
            }
        };
        $billing = $this->unit('billing', [$this->recordingChargeHandler(), $ticker], $this->channelsOf(['billing']));

        $billing->run('billing.ticker', ExecutionPollingMetadata::createWithTestingSetup());
        self::assertSame([], $billing->sendQueryWithRouting('billing.recorded'));

        $this->consume($billing, 'billing');

        self::assertSame(['tick'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_scheduled_method_of_a_unit_naming_a_handler_outside_the_unit_is_refused(): void
    {
        $ticker = new class () {
            #[Scheduled('shop.record', endpointId: 'billing.ticker')]
            public function tick(): string
            {
                return 'tick';
            }
        };

        $this->expectExceptionMessage($ticker::class . '::tick of composable unit `billing` sends to `shop.record`, and this unit has no handler and no message channel of that name, so the message would be lost. When `shop.record` is a handler of the service application or of another unit: a unit starts nothing outside itself, it returns a result, which follows the routing slip the service application wrote.');

        $this->unit('billing', [$this->recordingChargeHandler(), $ticker], $this->channelsOf(['billing']));
    }

    public function test_json_string_sent_with_its_media_type_and_metadata_is_decoded_into_the_command_class_of_the_unit_handler(): void
    {
        $handler = new class () {
            private array $charged = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(BillingChargeCard $command, #[Header('userId')] string $userId): void
            {
                $this->charged[] = [$command->orderId, $command->amount, $userId];
            }

            #[QueryHandler('billing.charged')]
            public function charged(): array
            {
                return $this->charged;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler, $this->jsonConverter()], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', '{"orderId":"order-1","amount":100}', MediaType::APPLICATION_JSON, ['userId' => 'user-1']);
        $this->consume($billing, 'billing');

        self::assertSame([['order-1', 100, 'user-1']], $billing->sendQueryWithRouting('billing.charged'));
    }

    public function test_json_string_published_with_its_media_type_and_metadata_is_decoded_into_the_event_class_of_the_unit_handler(): void
    {
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->billingOrderListener(), $this->jsonConverter()], $channels);
        $shop = $this->application([], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.was_placed', '{"orderId":"order-1"}', MediaType::APPLICATION_JSON, ['userId' => 'user-1']);
        $this->consume($billing, 'billing');

        self::assertSame([['order-1', 'user-1']], $billing->sendQueryWithRouting('billing.placed'));
    }

    public function test_event_object_without_a_name_published_by_the_application_stays_inside_the_application(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[Asynchronous('audit')]
            #[EventHandler('*', endpointId: 'audit.everything')]
            public function record(string $event): void
            {
                $this->recorded[] = $event;
            }

            #[QueryHandler('audit.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['audit']);
        $audit = $this->unit('audit', [$handler], $channels);
        $shop = $this->application([$this->jsonConverter()], $channels, [$this->configurationOf($audit)]);

        $shop->publishEvent(new UnnamedAuditEntry('logged-in'));
        $this->consume($audit, 'audit');
        self::assertSame([], $audit->sendQueryWithRouting('audit.recorded'));

        $shop->publishEventWithRouting('audit.logged_out', 'logged-out');
        $this->consume($audit, 'audit');

        self::assertSame(['logged-out'], $audit->sendQueryWithRouting('audit.recorded'));
    }

    public function test_command_sent_by_an_application_handler_reaches_the_queue_of_a_unit_with_the_envelope_and_no_framework_internal_header(): void
    {
        $storefront = new class () {
            #[CommandHandler('storefront.checkout')]
            public function checkout(string $orderId, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('billing.charge', '{"orderId":"' . $orderId . '"}', MediaType::APPLICATION_JSON);
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->recordingChargeHandler()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('storefront.checkout', 'order-1', metadata: ['userId' => 'user-1']);
        $wire = $shop->popRecordedMessagesFrom('billing')[0];
        $headers = $wire->getHeaders()->headers();

        self::assertSame('{"orderId":"order-1"}', $wire->getPayload());
        self::assertSame('billing.charge', $headers[MessageHeaders::ROUTING_SLIP]);
        self::assertSame(MediaType::APPLICATION_JSON, $headers[MessageHeaders::CONTENT_TYPE]);
        self::assertSame('user-1', $headers['userId']);
        self::assertArrayHasKey(MessageHeaders::MESSAGE_ID, $headers);
        self::assertArrayHasKey(MessageHeaders::TIMESTAMP, $headers);
        self::assertArrayHasKey(MessageHeaders::MESSAGE_CORRELATION_ID, $headers);
        self::assertArrayHasKey(MessageHeaders::PARENT_MESSAGE_ID, $headers);
        self::assertSame([], array_values(array_intersect(self::FRAMEWORK_INTERNAL_HEADERS, array_keys($headers))));
        self::assertSame([], $this->namesOfHeadersThatAreNotScalar($headers));
    }

    public function test_command_sent_from_a_console_command_of_the_application_reaches_the_queue_of_a_unit_without_the_console_parameters(): void
    {
        $storefront = new class () {
            #[ConsoleCommand('storefront:checkout')]
            public function checkout(string $orderId, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('billing.charge', '{"orderId":"' . $orderId . '"}', MediaType::APPLICATION_JSON);
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->recordingChargeHandler()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->runConsoleCommand('storefront:checkout', ['orderId' => 'order-1']);
        $wire = $shop->popRecordedMessagesFrom('billing')[0];
        $headers = $wire->getHeaders()->headers();
        $this->consume($billing, 'billing');

        self::assertSame('{"orderId":"order-1"}', $wire->getPayload());
        self::assertSame('billing.charge', $headers[MessageHeaders::ROUTING_SLIP]);
        self::assertSame([], array_values(array_filter(array_keys($headers), static fn (string $name): bool => str_contains($name, 'orderId'))));
        self::assertSame([], array_values(array_intersect(self::FRAMEWORK_INTERNAL_HEADERS, array_keys($headers))));
        self::assertSame(['{"orderId":"order-1"}'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_event_recorded_by_an_aggregate_of_the_application_reaches_the_queue_of_a_unit_without_aggregate_internals(): void
    {
        $channels = ['billing' => $this->jsonQueue('billing')];
        $billing = $this->unit('billing', [$this->billingOrderListener(), $this->jsonConverter()], $channels);
        $shop = $this->application([$this->placedOrder(), OrderWasPlaced::class, $this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.open', 'order-7', metadata: ['userId' => 'user-1']);
        $wire = $shop->popRecordedMessagesFrom('billing')[0];
        $headers = $wire->getHeaders()->headers();
        $this->consume($billing, 'billing');

        self::assertSame('{"orderId":"order-7"}', $wire->getPayload());
        self::assertSame('billing.whenOrderWasPlaced', $headers[MessageHeaders::ROUTING_SLIP]);
        self::assertSame(MediaType::APPLICATION_JSON, $headers[MessageHeaders::CONTENT_TYPE]);
        self::assertSame('user-1', $headers['userId']);
        self::assertSame([], array_values(array_intersect(self::FRAMEWORK_INTERNAL_HEADERS, array_keys($headers))));
        self::assertSame([], $this->namesOfHeadersThatAreNotScalar($headers));
        self::assertSame([['order-7', 'user-1']], $billing->sendQueryWithRouting('billing.placed'));
    }

    public function test_result_of_a_unit_handler_returns_to_the_queue_of_the_application_without_consumer_or_bus_routing_headers(): void
    {
        $storefront = new class () {
            private array $shown = [];

            #[CommandHandler('storefront.quote', outputChannelName: 'storefront.quoting')]
            public function quote(string $amount): string
            {
                return $amount;
            }

            #[Orchestrator(inputChannelName: 'storefront.quoting')]
            public function quoting(): array
            {
                return ['pricing.quote', 'storefront.showQuote'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('storefront.showQuote', endpointId: 'storefront.showQuote.endpoint')]
            public function show(string $amount): void
            {
                $this->shown[] = $amount;
            }

            #[QueryHandler('storefront.shown')]
            public function shown(): array
            {
                return $this->shown;
            }
        };
        $handler = new class () {
            #[Asynchronous('pricing')]
            #[CommandHandler('pricing.quote', endpointId: 'pricing.quote.endpoint')]
            public function quote(string $amount): string
            {
                return (string) ((int) $amount * 2);
            }
        };
        $channels = $this->channelsOf(['shop_app', 'pricing']);
        $pricing = $this->unit('pricing', [$handler], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($pricing)]);

        $shop->sendCommandWithRouting('storefront.quote', '100', metadata: ['userId' => 'user-1']);
        $sent = $shop->popRecordedMessagesFrom('pricing')[0]->getHeaders()->headers();
        $this->consume($pricing, 'pricing');
        $wire = $pricing->popRecordedMessagesFrom('shop_app')[0];
        $headers = $wire->getHeaders()->headers();
        $this->consume($shop, 'shop_app');

        self::assertSame('pricing.quote,shop_app,storefront.showQuote', $sent[MessageHeaders::ROUTING_SLIP]);
        self::assertSame([], array_values(array_intersect(self::FRAMEWORK_INTERNAL_HEADERS, array_keys($sent))));
        self::assertSame('200', $wire->getPayload());
        self::assertSame('storefront.showQuote', $headers[MessageHeaders::ROUTING_SLIP]);
        self::assertSame(MediaType::TEXT_PLAIN, $headers[MessageHeaders::CONTENT_TYPE]);
        self::assertSame('user-1', $headers['userId']);
        self::assertSame([], array_values(array_intersect(self::FRAMEWORK_INTERNAL_HEADERS, array_keys($headers))));
        self::assertSame([], $this->namesOfHeadersThatAreNotScalar($headers));
        self::assertSame(['200'], $shop->sendQueryWithRouting('storefront.shown'));
    }

    public function test_result_of_an_asynchronous_application_handler_reaches_the_queue_of_a_unit_without_consumer_or_bus_routing_headers(): void
    {
        $storefront = new class () {
            #[Asynchronous('shop_app')]
            #[CommandHandler('storefront.checkout', endpointId: 'storefront.checkout.endpoint', outputChannelName: 'billing.charge')]
            public function checkout(string $orderId): string
            {
                return $orderId . ':checked-out';
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->recordingChargeHandler()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('storefront.checkout', 'order-1', metadata: ['userId' => 'user-1']);
        $this->consume($shop, 'shop_app');
        $wire = $shop->popRecordedMessagesFrom('billing')[0];
        $headers = $wire->getHeaders()->headers();
        $this->consume($billing, 'billing');

        self::assertSame('order-1:checked-out', $wire->getPayload());
        self::assertSame('billing.charge', $headers[MessageHeaders::ROUTING_SLIP]);
        self::assertSame('user-1', $headers['userId']);
        self::assertSame([], array_values(array_intersect(self::FRAMEWORK_INTERNAL_HEADERS, array_keys($headers))));
        self::assertSame([], $this->namesOfHeadersThatAreNotScalar($headers));
        self::assertSame(['order-1:checked-out'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_array_header_given_by_the_application_reaches_the_unit_as_json_text_when_a_converter_encodes_it(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId, #[Header('tags')] string $tags): void
            {
                $this->recorded[] = [$orderId, $tags];
            }

            #[QueryHandler('billing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$this->jsonConverter()], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('billing.charge', 'order-1', metadata: ['tags' => ['vip', 'eu']]);
        $this->consume($billing, 'billing');

        self::assertSame([['order-1', '["vip","eu"]']], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_result_of_an_application_event_handler_reaches_the_queue_of_a_unit_without_the_event_bus_routing_headers(): void
    {
        $storefront = new class () {
            #[EventHandler('order.was_placed', endpointId: 'storefront.whenOrderWasPlaced', outputChannelName: 'billing.charge')]
            public function whenPlaced(string $orderId): string
            {
                return $orderId . ':placed';
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$this->recordingChargeHandler()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->publishEventWithRouting('order.was_placed', 'order-1', metadata: ['userId' => 'user-1']);
        $wire = $shop->popRecordedMessagesFrom('billing')[0];
        $headers = $wire->getHeaders()->headers();
        $this->consume($billing, 'billing');

        self::assertSame('order-1:placed', $wire->getPayload());
        self::assertSame('billing.charge', $headers[MessageHeaders::ROUTING_SLIP]);
        self::assertSame('user-1', $headers['userId']);
        self::assertSame([], array_values(array_intersect(self::FRAMEWORK_INTERNAL_HEADERS, array_keys($headers))));
        self::assertSame([], $this->namesOfHeadersThatAreNotScalar($headers));
        self::assertSame(['order-1:placed'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_conversation_of_more_than_thirty_two_messages_driven_by_the_application_with_a_unit_completes(): void
    {
        $orders = new class () {
            private array $pings = [];

            #[CommandHandler('orders.serve', outputChannelName: 'orders.volley')]
            public function serve(string $count): string
            {
                $this->pings[] = (int) $count;

                return (string) ((int) $count + 1);
            }

            #[Orchestrator(inputChannelName: 'orders.volley')]
            public function volley(): array
            {
                return ['billing.pong', 'orders.ping'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('orders.ping', endpointId: 'orders.ping.endpoint', outputChannelName: 'orders.volley')]
            public function ping(string $count): ?string
            {
                $this->pings[] = (int) $count;

                return (int) $count < 40 ? (string) ((int) $count + 1) : null;
            }

            #[QueryHandler('orders.pings')]
            public function pings(): array
            {
                return $this->pings;
            }
        };
        $handler = new class () {
            private array $pongs = [];

            #[Asynchronous('billing')]
            #[InternalHandler('billing.pong', endpointId: 'billing.pong.endpoint')]
            public function pong(string $count): string
            {
                $this->pongs[] = (int) $count;

                return (string) ((int) $count + 1);
            }

            #[QueryHandler('billing.pongs')]
            public function pongs(): array
            {
                return $this->pongs;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $shop = $this->application([$orders], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('orders.serve', '0');
        for ($round = 0; $round < 25; $round++) {
            $this->consume($billing, 'billing');
            $this->consume($shop, 'shop_app');
        }

        self::assertSame(range(0, 40, 2), $shop->sendQueryWithRouting('orders.pings'));
        self::assertSame(range(1, 39, 2), $billing->sendQueryWithRouting('billing.pongs'));
    }

    public function test_handler_of_a_unit_is_reached_by_a_distributed_bus_command_the_application_passes_on_and_by_the_command_bus_of_the_application(): void
    {
        $partnerDesk = new class () {
            #[Distributed]
            #[CommandHandler('shop.chargeForPartner', outputChannelName: 'billing.charge')]
            public function chargeForPartner(string $orderId): string
            {
                return $orderId;
            }
        };
        $channels = $this->channelsOf(['billing', 'distributed_shop']);
        $billing = $this->unit('billing', [$this->recordingChargeHandler()], [$channels['billing']]);
        $shop = $this->application([$partnerDesk], $channels, [$this->configurationOf($billing)]);
        $partner = $this->service('partner', [], [$channels['distributed_shop'], DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'shop', channelName: 'distributed_shop')]);

        $partner->getDistributedBus()->sendCommand('shop', 'shop.chargeForPartner', 'via-distributed-bus');
        $this->consume($shop, 'distributed_shop');
        $shop->sendCommandWithRouting('billing.charge', 'via-composable');
        $this->consume($billing, 'billing');

        self::assertSame(['via-distributed-bus', 'via-composable'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_application_handler_sends_over_the_distributed_bus_to_another_service_and_with_the_command_bus_to_a_unit(): void
    {
        $storefront = new class () {
            #[CommandHandler('storefront.checkout')]
            public function checkout(string $orderId, CommandBus $commandBus, DistributedBus $distributedBus): void
            {
                $distributedBus->sendCommand('warehouse', 'warehouse.reserve', $orderId);
                $commandBus->sendWithRouting('billing.charge', $orderId);
            }
        };
        $warehouseHandler = new class () {
            private array $reserved = [];

            #[Distributed]
            #[CommandHandler('warehouse.reserve')]
            public function reserve(string $orderId): void
            {
                $this->reserved[] = $orderId;
            }

            #[QueryHandler('warehouse.reserved')]
            public function reserved(): array
            {
                return $this->reserved;
            }
        };
        $channels = $this->channelsOf(['billing', 'distributed_warehouse']);
        $billing = $this->unit('billing', [$this->recordingChargeHandler()], [$channels['billing']]);
        $shop = $this->application(
            [$storefront],
            $channels,
            [$this->configurationOf($billing)],
            [DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'warehouse', channelName: 'distributed_warehouse')],
        );
        $warehouse = $this->service('warehouse', [$warehouseHandler], [$channels['distributed_warehouse']]);

        $shop->sendCommandWithRouting('storefront.checkout', 'order-1');
        $this->consume($warehouse, 'distributed_warehouse');
        $this->consume($billing, 'billing');

        self::assertSame(['order-1'], $warehouse->sendQueryWithRouting('warehouse.reserved'));
        self::assertSame(['order-1'], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_distributed_bus_command_arriving_on_the_queue_of_the_application_that_units_return_results_to_is_handled(): void
    {
        $storefront = new class () {
            private array $recorded = [];

            #[CommandHandler('storefront.checkout', outputChannelName: 'storefront.charging')]
            public function checkout(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'storefront.charging')]
            public function charging(): array
            {
                return ['billing.quote', 'storefront.record'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('storefront.record', endpointId: 'storefront.record.endpoint')]
            public function record(string $entry): void
            {
                $this->recorded[] = 'from-unit:' . $entry;
            }

            #[Distributed]
            #[CommandHandler('shop.note')]
            public function note(string $entry): void
            {
                $this->recorded[] = 'from-partner:' . $entry;
            }

            #[QueryHandler('storefront.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->quotingHandler()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);
        $partner = $this->service('partner', [], [$channels['shop_app'], DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'shop', channelName: 'shop_app')]);

        $partner->getDistributedBus()->sendCommand('shop', 'shop.note', 'note-1');
        $shop->sendCommandWithRouting('storefront.checkout', 'order-1');
        $this->consume($billing, 'billing');
        $this->consume($shop, 'shop_app');

        self::assertSame(['from-partner:note-1', 'from-unit:10'], $shop->sendQueryWithRouting('storefront.recorded'));
    }

    public function test_asynchronous_transformer_of_the_application_on_the_queue_units_return_results_to_keeps_running(): void
    {
        $storefront = new class () {
            private array $recorded = [];

            #[CommandHandler('storefront.note', outputChannelName: 'storefront.shout')]
            public function note(string $entry): string
            {
                return $entry;
            }

            #[Asynchronous('shop_app')]
            #[Transformer('storefront.shout', endpointId: 'storefront.shout.endpoint', outputChannelName: 'storefront.keep')]
            public function shout(string $entry): string
            {
                return strtoupper($entry);
            }

            #[InternalHandler('storefront.keep')]
            public function keep(string $entry): void
            {
                $this->recorded[] = $entry;
            }

            #[CommandHandler('storefront.checkout', outputChannelName: 'storefront.charging')]
            public function checkout(string $orderId): string
            {
                return $orderId;
            }

            #[Orchestrator(inputChannelName: 'storefront.charging')]
            public function charging(): array
            {
                return ['billing.quote', 'storefront.record'];
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('storefront.record', endpointId: 'storefront.record.endpoint')]
            public function record(string $entry): void
            {
                $this->recorded[] = 'from-unit:' . $entry;
            }

            #[QueryHandler('storefront.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->quotingHandler()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);

        $shop->sendCommandWithRouting('storefront.note', 'note');
        $shop->sendCommandWithRouting('storefront.checkout', 'order-1');
        $this->consume($billing, 'billing');
        $this->consume($shop, 'shop_app');

        self::assertSame(['NOTE', 'from-unit:10'], $shop->sendQueryWithRouting('storefront.recorded'));
    }

    public function test_message_naming_first_the_input_channel_of_a_router_of_the_application_is_rejected_on_the_queue_units_return_results_to(): void
    {
        $storefront = new class () {
            private array $recorded = [];

            #[Router('storefront.route')]
            public function route(string $entry): string
            {
                return 'storefront.record';
            }

            #[Asynchronous('shop_app')]
            #[InternalHandler('storefront.record', endpointId: 'storefront.record.endpoint')]
            public function record(string $entry): void
            {
                $this->recorded[] = $entry;
            }

            #[QueryHandler('storefront.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['shop_app', 'billing']);
        $billing = $this->unit('billing', [$this->quotingHandler()], $channels);
        $shop = $this->application([$storefront], $channels, [$this->configurationOf($billing)]);
        $this->sendFromOutside($channels['shop_app'], 'order-1', [MessageHeaders::ROUTING_SLIP => 'storefront.route', MessageHeaders::CONTENT_TYPE => MediaType::TEXT_PLAIN]);

        $rejection = null;
        try {
            $this->consume($shop, 'shop_app');
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }

        self::assertStringContainsString('Service application `shop` rejected a message received on `shop_app`: handler-not-exported. Its routing slip `storefront.route` starts with `storefront.route`, which is no handler reachable through `shop_app`, so nothing was invoked.', (string) $rejection);
        self::assertSame([], $shop->sendQueryWithRouting('storefront.recorded'));
    }

    public function test_distributed_bus_command_arriving_on_the_queue_of_a_unit_is_rejected_and_nothing_is_invoked(): void
    {
        $handler = new class () {
            private array $recorded = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }

            #[QueryHandler('billing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
        $channels = $this->channelsOf(['billing']);
        $billing = $this->unit('billing', [$handler], $channels);
        $partner = $this->service('partner', [], [$channels['billing'], DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'shop', channelName: 'billing')]);
        $partner->getDistributedBus()->sendCommand('shop', 'billing.charge', 'order-1');

        $rejection = null;
        try {
            $this->consume($billing, 'billing');
        } catch (Throwable $exception) {
            $rejection = $exception->getMessage();
        }

        self::assertStringContainsString('Composable unit `billing` rejected a message received on `billing`: handler-not-exported. Its routing slip `ecotone.distributed.invoke` starts with `ecotone.distributed.invoke`, which is no handler reachable through `billing`, so nothing was invoked.', (string) $rejection);
        self::assertSame([], $billing->sendQueryWithRouting('billing.recorded'));
    }

    public function test_distributed_handler_in_a_unit_is_refused_naming_the_application_as_the_place_to_receive_it(): void
    {
        $handler = new class () {
            #[Distributed]
            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
            }
        };

        $this->expectExceptionMessage('Handler ' . $handler::class . '::charge (`billing.charge`) of composable unit `billing` is #[Distributed], and a unit receives messages from its own service application only: a Distributed Bus message of another service would be rejected on the queue of the unit. Remove #[Distributed] from it, and receive the message of the other service in a #[Distributed] handler of the service application, which passes it on with an outputChannelName or a command naming `billing.charge`.');

        $this->unit('billing', [$handler], $this->channelsOf(['billing']));
    }

    public function test_unit_handler_asynchronous_on_a_channel_that_is_not_a_queue_is_refused(): void
    {
        $handler = $this->recordingChargeHandler();

        $this->expectExceptionMessage('Handler ' . $handler::class . "::charge (`billing.charge`) of composable unit `billing` is #[Asynchronous] on `billing`, and no queue channel of that name is registered. Register it, for example AmqpBackedMessageChannelBuilder::create('billing'), or SimpleMessageChannelBuilder::createQueueChannel('billing') in tests.");

        EcotoneLite::composableUnit(
            'billing',
            [$handler::class],
            [$handler],
            [ServiceConfiguration::createWithDefaults()->withServiceName('shop'), SimpleMessageChannelBuilder::createDirectMessageChannel('billing')],
            [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_configuration_of_a_unit_with_an_aggregate_a_saga_services_an_orchestrator_a_router_and_query_handlers_lists_exactly_its_named_handlers(): void
    {
        $accounts = $this->unit(
            'accounts',
            [$this->account(), $this->onboarding(), $this->accountsService()],
            $this->channelsOf(['accounts', 'accounts_events']),
        );

        $accounts->runConsoleCommand('ecotone:composable:config', []);

        self::assertSame(
            [
                'unitVersion' => 1,
                'service' => 'shop',
                'unit' => 'accounts',
                'transport' => 'in-memory',
                'handlers' => [
                    'accounts.audit' => 'accounts',
                    'accounts.deposit' => 'accounts',
                    'accounts.notify' => 'accounts',
                    'accounts.onboarding.whenOrderWasPlaced' => 'accounts_events',
                    'accounts.onboarding.whenPaymentChanged' => 'accounts_events',
                    'accounts.open' => 'accounts',
                    'accounts.review' => 'accounts',
                    'accounts.whenPaymentChanged' => 'accounts_events',
                ],
                'commands' => [
                    'accounts.deposit' => 'accounts.deposit',
                    'accounts.notify' => 'accounts.notify',
                    'accounts.open' => 'accounts.open',
                ],
                'subscriptions' => [
                    ['pattern' => 'order.was_placed', 'handler' => 'accounts.onboarding.whenOrderWasPlaced'],
                    ['pattern' => 'payment.*', 'handler' => 'accounts.onboarding.whenPaymentChanged'],
                    ['pattern' => 'payment.*', 'handler' => 'accounts.whenPaymentChanged'],
                ],
            ],
            json_decode($accounts->getInMemoryConsoleWriter()->getWrittenContent(), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertSame(0, $accounts->sendQueryWithRouting('accounts.count'));
    }

    private function recordingChargeHandler(): object
    {
        return new class () {
            private array $recorded = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.charge', endpointId: 'billing.charge.endpoint')]
            public function charge(string $orderId): void
            {
                $this->recorded[] = $orderId;
            }

            #[QueryHandler('billing.recorded')]
            public function recorded(): array
            {
                return $this->recorded;
            }
        };
    }

    private function quotingHandler(): object
    {
        return new class () {
            private array $quoted = [];

            #[Asynchronous('billing')]
            #[CommandHandler('billing.quote', endpointId: 'billing.quote.endpoint')]
            public function quote(string $orderId): int
            {
                $this->quoted[] = $orderId;

                return 10;
            }

            #[QueryHandler('billing.quoted')]
            public function quoted(): array
            {
                return $this->quoted;
            }
        };
    }

    private function billingOrderListener(): object
    {
        return new class () {
            private array $placed = [];

            #[Asynchronous('billing')]
            #[EventHandler('order.was_placed', endpointId: 'billing.whenOrderWasPlaced')]
            public function whenPlaced(BillingOrderWasPlaced $event, #[Headers] array $headers): void
            {
                $this->placed[] = [$event->orderId, $headers['userId'] ?? null];
            }

            #[QueryHandler('billing.placed')]
            public function placed(): array
            {
                return $this->placed;
            }
        };
    }

    private function accountsService(): object
    {
        return new class () {
            #[Asynchronous('accounts')]
            #[CommandHandler('accounts.notify', endpointId: 'accounts.notify.endpoint', outputChannelName: 'accounts.route')]
            public function notify(string $text): string
            {
                return $text;
            }

            #[Router('accounts.route')]
            public function route(string $text): string
            {
                return 'accounts.audit';
            }

            #[Asynchronous('accounts_events')]
            #[EventHandler('payment.*', endpointId: 'accounts.whenPaymentChanged')]
            public function whenPaymentChanged(string $payload): void
            {
            }

            #[Asynchronous('accounts')]
            #[InternalHandler('accounts.audit', endpointId: 'accounts.audit.endpoint')]
            public function audit(string $entry): void
            {
            }

            #[Asynchronous('accounts')]
            #[Orchestrator(inputChannelName: 'accounts.review', endpointId: 'accounts.review.endpoint')]
            public function review(): array
            {
                return ['accounts.audit'];
            }

            #[QueryHandler('accounts.count')]
            public function count(): int
            {
                return 0;
            }
        };
    }

    private function billingAccount(): string
    {
        return (new #[Aggregate] #[Asynchronous('billing')] class () {
            private int $balance = 0;

            #[Identifier]
            private string $accountId;

            #[CommandHandler('billing.openAccount', endpointId: 'billing.openAccount.endpoint')]
            public static function open(OpenBillingAccount $command): self
            {
                $created = new self();
                $created->accountId = $command->accountId;

                return $created;
            }

            #[CommandHandler('billing.deposit', endpointId: 'billing.deposit.endpoint')]
            public function deposit(BillingDeposit $command): void
            {
                $this->balance += $command->amount;
            }

            public function balance(): int
            {
                return $this->balance;
            }
        })::class;
    }

    private function placedOrder(): string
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

    private function account(): string
    {
        return (new #[Aggregate] #[Asynchronous('accounts')] class () {
            private int $balance = 0;

            #[Identifier]
            private string $accountId;

            #[CommandHandler('accounts.open', endpointId: 'accounts.open.endpoint')]
            public static function open(OpenAccount $command): self
            {
                $account = new self();
                $account->accountId = $command->accountId;

                return $account;
            }

            #[CommandHandler('accounts.deposit', endpointId: 'accounts.deposit.endpoint')]
            public function deposit(DepositMoney $command): void
            {
                $this->balance += $command->amount;
            }

            #[QueryHandler('accounts.balance')]
            public function balance(): int
            {
                return $this->balance;
            }
        })::class;
    }

    private function onboarding(): string
    {
        return (new #[Saga] #[Asynchronous('accounts_events')] class () {
            #[Identifier]
            private string $orderId;

            #[EventHandler('order.was_placed', endpointId: 'accounts.onboarding.whenOrderWasPlaced')]
            public static function start(AccountOrderPlaced $event): self
            {
                $onboarding = new self();
                $onboarding->orderId = $event->orderId;

                return $onboarding;
            }

            #[EventHandler('payment.*', endpointId: 'accounts.onboarding.whenPaymentChanged')]
            public function whenPaymentChanged(AccountPaymentCharged $event): void
            {
            }

            #[QueryHandler('accounts.onboarding.orderId')]
            public function orderId(): string
            {
                return $this->orderId;
            }
        })::class;
    }

    /**
     * @param array<string, mixed> $headers
     * @return list<string>
     */
    private function namesOfHeadersThatAreNotScalar(array $headers): array
    {
        return array_keys(array_filter(
            array_diff_key($headers, [self::ACKNOWLEDGE_CALLBACK_OF_THE_TEST_QUEUE => true]),
            static fn (mixed $value): bool => ! is_scalar($value),
        ));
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
            testConfiguration: $this->spyingOn($channels),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    /**
     * @param array<int|string, object|string> $handlers
     * @param array<int|string, MessageChannelBuilder> $channels
     * @param list<ComposableUnit> $units
     * @param list<object> $extensionObjects
     */
    private function application(array $handlers, array $channels, array $units, array $extensionObjects = []): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            array_map(static fn (object|string $handler): string => is_object($handler) ? $handler::class : $handler, array_values($handlers)),
            array_values(array_filter($handlers, is_object(...))),
            extensionObjects: [
                ServiceConfiguration::createWithDefaults()->withServiceName('shop'),
                ...array_values($channels),
                ...$units,
                ...$extensionObjects,
            ],
            enabledModules: [],
            testConfiguration: $this->spyingOn($channels),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    /**
     * @param list<object> $handlers
     * @param list<object> $extensionObjects
     */
    private function service(string $name, array $handlers, array $extensionObjects): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            array_map(static fn (object $handler): string => $handler::class, $handlers),
            $handlers,
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withServiceName($name), ...$extensionObjects],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    /**
     * @param array<int|string, MessageChannelBuilder> $channels
     */
    private function spyingOn(array $channels): TestConfiguration
    {
        $testConfiguration = TestConfiguration::createWithDefaults();
        foreach ($channels as $channel) {
            $testConfiguration = $testConfiguration->withSpyOnChannel($channel->getMessageChannelName());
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

    private function jsonQueue(string $name): MessageChannelBuilder
    {
        return SimpleMessageChannelBuilder::createQueueChannel($name, conversionMediaType: MediaType::APPLICATION_JSON);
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

    private function sendFromOutside(MessageChannelBuilder $queue, string $payload, array $headers): void
    {
        EcotoneLite::bootstrapFlowTesting(extensionObjects: [$queue], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE)
            ->sendDirectToChannel($queue->getMessageChannelName(), $payload, $headers);
    }
}

final class BillingChargeCard
{
    public function __construct(public readonly string $orderId, public readonly int $amount)
    {
    }
}

final class StorefrontOpenAccount
{
    public function __construct(public readonly string $accountId)
    {
    }
}

final class OpenBillingAccount
{
    public function __construct(public readonly string $accountId)
    {
    }
}

final class StorefrontDeposit
{
    public function __construct(public readonly string $accountId, public readonly int $amount)
    {
    }
}

final class BillingDeposit
{
    public function __construct(public readonly string $accountId, public readonly int $amount)
    {
    }
}

final class StorefrontQuoteRequest
{
    public function __construct(public readonly int $amount)
    {
    }
}

final class PricingQuoteRequest
{
    public function __construct(public readonly int $amount)
    {
    }
}

final class PricingQuote
{
    public function __construct(public readonly int $amount)
    {
    }
}

final class StorefrontQuote
{
    public function __construct(public readonly int $amount)
    {
    }
}

interface BillingGateway
{
    #[BusinessMethod('billing.charge')]
    public function charge(string $orderId): void;
}

interface PricingGateway
{
    #[BusinessMethod('pricing.record')]
    public function record(string $amount): void;
}

interface ApplicationQueueGateway
{
    #[BusinessMethod('shop_app')]
    public function send(string $orderId): void;
}

interface BillingQuoteGateway
{
    #[BusinessMethod('billing.quote')]
    public function quote(string $orderId): int;
}

interface BillingNullableQuoteGateway
{
    #[BusinessMethod('billing.quote')]
    public function quote(string $orderId): ?int;
}

#[NamedEvent('order.was_placed')]
final class OrderWasPlaced
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class BillingOrderWasPlaced
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class UnnamedAuditEntry
{
    public function __construct(public readonly string $text)
    {
    }
}

final class OpenAccount
{
    public function __construct(public readonly string $accountId)
    {
    }
}

final class DepositMoney
{
    public function __construct(public readonly string $accountId, public readonly int $amount)
    {
    }
}

final class AccountOrderPlaced
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class AccountPaymentCharged
{
    public function __construct(public readonly string $orderId)
    {
    }
}
