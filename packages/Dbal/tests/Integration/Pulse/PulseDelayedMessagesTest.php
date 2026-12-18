<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Pulse;

use DateTimeImmutable;
use DateTimeZone;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DatabaseSetupManager;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Test\LicenceTesting;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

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
 *
 * @internal
 */
final class PulseDelayedMessagesTest extends DbalMessagingTestCase
{
    private object $pulse;
    private object $orders;
    private FlowTestSupport $orderService;
    private FlowTestSupport $pulseService;

    public function test_a_delayed_message_is_listed_with_the_time_it_is_scheduled_for_and_a_ready_one_is_not(): void
    {
        $this->bootstrap();
        $this->place('coffee');
        $this->place('tea', delayInMilliseconds: 60_000, metadata: ['orderId' => 'order-77']);

        $reply = $this->delayedOf(['channel' => 'orders']);

        self::assertSame('query-1', $reply['queryId']);
        self::assertSame('orders', $reply['channel']);
        self::assertSame(1, $reply['total']);
        self::assertSame(1, $reply['page']);
        self::assertSame(25, $reply['perPage']);
        self::assertCount(1, $reply['messages']);
        $message = $reply['messages'][0];
        self::assertSame('2026-10-20T12:01:00+00:00', $message['delayedUntil']);
        self::assertSame('2026-10-20T12:00:00+00:00', $message['publishedAt']);
        self::assertSame('tea', $message['payload']);
        self::assertSame('order.place', $message['messageName']);
        self::assertSame('order-77', $message['headers']['orderId']);
        self::assertSame($message['headers'][MessageHeaders::MESSAGE_ID], $message['messageId']);
    }

    public function test_a_delayed_message_is_found_by_a_header_value_among_many(): void
    {
        $this->bootstrap();
        foreach (range(1, 40) as $number) {
            $this->place('order ' . $number, delayInMilliseconds: 60_000 + $number, metadata: ['orderId' => 'order-' . $number]);
        }
        $this->place('the one', delayInMilliseconds: 90_000, metadata: ['orderId' => 'Needle-In-Headers']);

        $reply = $this->delayedOf(['channel' => 'orders', 'search' => 'needle-in-HEADERS']);

        self::assertSame(1, $reply['total']);
        self::assertSame('needle-in-HEADERS', $reply['search']);
        self::assertSame(['the one'], array_column($reply['messages'], 'payload'));
    }

    public function test_a_delayed_message_is_found_by_a_value_in_its_payload(): void
    {
        $this->bootstrap();
        $this->place('coffee for table 7', delayInMilliseconds: 60_000);
        $this->place('tea for table 9', delayInMilliseconds: 60_000);

        $reply = $this->delayedOf(['channel' => 'orders', 'search' => 'TABLE 9']);

        self::assertSame(['tea for table 9'], array_column($reply['messages'], 'payload'));
    }

    public function test_a_percent_or_underscore_in_the_search_is_matched_as_text(): void
    {
        $this->bootstrap();
        $this->place('discount 100% off', delayInMilliseconds: 60_000);
        $this->place('discount 100 off', delayInMilliseconds: 60_000);
        $this->place('snake_case', delayInMilliseconds: 60_000);
        $this->place('snakeXcase', delayInMilliseconds: 60_000);

        self::assertSame(['discount 100% off'], array_column($this->delayedOf(['channel' => 'orders', 'search' => '100%'])['messages'], 'payload'));
        self::assertSame(['snake_case'], array_column($this->delayedOf(['channel' => 'orders', 'search' => 'snake_'])['messages'], 'payload'));
    }

    public function test_a_search_matching_nothing_lists_no_messages(): void
    {
        $this->bootstrap();
        $this->place('tea', delayInMilliseconds: 60_000);

        $reply = $this->delayedOf(['channel' => 'orders', 'search' => 'espresso']);

        self::assertSame(0, $reply['total']);
        self::assertSame([], $reply['messages']);
    }

    public function test_delayed_messages_are_paged_soonest_first_with_their_total(): void
    {
        $this->bootstrap();
        $this->place('third', delayInMilliseconds: 180_000);
        $this->place('first', delayInMilliseconds: 60_000);
        $this->place('second', delayInMilliseconds: 120_000);

        $firstPage = $this->delayedOf(['channel' => 'orders', 'page' => 1, 'perPage' => 2]);
        $secondPage = $this->delayedOf(['channel' => 'orders', 'page' => 2, 'perPage' => 2]);

        self::assertSame(3, $firstPage['total']);
        self::assertSame(['first', 'second'], array_column($firstPage['messages'], 'payload'));
        self::assertSame(3, $secondPage['total']);
        self::assertSame(['third'], array_column($secondPage['messages'], 'payload'));
    }

    public function test_a_message_whose_delay_has_passed_leaves_the_list(): void
    {
        $this->bootstrap();
        $this->place('soon', delayInMilliseconds: 60_000);
        $this->place('later', delayInMilliseconds: 600_000);

        $this->orderService->advanceTimeBy(Duration::seconds(60));

        self::assertSame(['later'], array_column($this->delayedOf(['channel' => 'orders'])['messages'], 'payload'));
        $this->orderService->run('orders', ExecutionPollingMetadata::createWithTestingSetup());
        self::assertSame(['soon'], $this->orders->placed);
    }

    public function test_a_delayed_message_carries_its_priority_and_the_time_it_expires(): void
    {
        $this->bootstrap();
        $this->place('urgent', delayInMilliseconds: 60_000, metadata: [MessageHeaders::PRIORITY => 5, MessageHeaders::TIME_TO_LIVE => 120_000]);
        $this->place('usual', delayInMilliseconds: 90_000);

        $messages = array_column($this->delayedOf(['channel' => 'orders'])['messages'], null, 'payload');

        self::assertSame(5, $messages['urgent']['priority']);
        self::assertSame('2026-10-20T12:02:00+00:00', $messages['urgent']['expiresAt']);
        self::assertSame(1, $messages['usual']['priority']);
        self::assertNull($messages['usual']['expiresAt']);
    }

    public function test_a_delayed_message_is_found_by_a_header_value_with_a_backslash_a_slash_a_quote_or_an_accent(): void
    {
        $this->bootstrap();
        $this->place('by class', delayInMilliseconds: 60_000, metadata: ['origin' => 'App\\Order\\PlaceOrder']);
        $this->place('by url', delayInMilliseconds: 60_000, metadata: ['origin' => 'https://shop.example/orders/7']);
        $this->place('by quote', delayInMilliseconds: 60_000, metadata: ['origin' => 'the "gold" plan']);
        $this->place('by accent', delayInMilliseconds: 60_000, metadata: ['origin' => 'Zoë Żak']);

        $found = fn (string $search): array => array_column($this->delayedOf(['channel' => 'orders', 'search' => $search])['messages'], 'payload');

        self::assertSame(['by class'], $found('app\\order\\placeorder'));
        self::assertSame(['by url'], $found('shop.example/orders/7'));
        self::assertSame(['by quote'], $found('"gold"'));
        self::assertSame(['by accent'], $found('ZOë Żak'));
    }

    public function test_a_failed_message_waiting_for_its_delayed_retry_is_listed(): void
    {
        $this->bootstrap();
        $this->orders->failing = true;
        $this->place('fragile');

        $this->orderService->run('orders', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
        $reply = $this->delayedOf(['channel' => 'orders']);

        self::assertSame(['fragile'], array_column($reply['messages'], 'payload'));
        self::assertSame('2026-10-20T12:05:00+00:00', $reply['messages'][0]['delayedUntil']);
        self::assertSame('order.place', $reply['messages'][0]['messageName']);
    }

    public function test_only_the_delayed_messages_of_the_asked_channel_are_listed(): void
    {
        $this->bootstrap();
        $this->place('tea', delayInMilliseconds: 60_000);
        $this->orderService->getGateway(CommandBus::class)->sendWithRouting('order.audit', 'audited', metadata: [MessageHeaders::DELIVERY_DELAY => 60_000]);

        self::assertSame(['tea'], array_column($this->delayedOf(['channel' => 'orders'])['messages'], 'payload'));
        self::assertSame(['audited'], array_column($this->delayedOf(['channel' => 'audit'])['messages'], 'payload'));
    }

    public function test_a_long_payload_is_cut_and_says_so(): void
    {
        $this->bootstrap();
        $this->place(str_repeat('a', 6000), delayInMilliseconds: 60_000);

        $payload = $this->delayedOf(['channel' => 'orders'])['messages'][0]['payload'];

        self::assertSame(4096, strlen($payload));
        self::assertStringEndsWith("\n... [truncated]", $payload);
    }

    public function test_a_channel_the_service_does_not_have_is_refused_naming_the_dbal_channels(): void
    {
        $this->bootstrap();

        $reply = $this->delayedOf(['channel' => 'unknown']);

        self::assertSame("Service order_service was asked by Pulse for the delayed messages of channel `unknown`, but it has no DBAL message channel of that name. Ask for one of its DBAL channels: audit, orders. A new one is registered with DbalBackedMessageChannelBuilder::create('unknown') in a #[ServiceContext].", $reply['message']);
        self::assertSame('ecotone.pulse.channels.delayed', $reply['requestKind']);
        self::assertSame('query-1', $reply['queryId']);
    }

    public function test_a_channel_of_another_transport_is_refused_naming_the_dbal_channels(): void
    {
        $this->bootstrap();

        $reply = $this->delayedOf(['channel' => 'order_channel']);

        self::assertSame("Service order_service was asked by Pulse for the delayed messages of channel `order_channel`, but it has no DBAL message channel of that name. Ask for one of its DBAL channels: audit, orders. A new one is registered with DbalBackedMessageChannelBuilder::create('order_channel') in a #[ServiceContext].", $reply['message']);
    }

    public function test_a_query_that_is_not_a_json_object_is_refused(): void
    {
        $this->bootstrap();

        $reply = $this->ask('[]');

        self::assertSame('A Pulse delayed messages query payload must be a JSON object such as {"channel": "orders", "search": "order-123", "page": 1, "perPage": 25}, but `[]` was sent.', $reply['message']);
    }

    public function test_a_query_without_a_channel_is_refused(): void
    {
        $this->bootstrap();

        $reply = $this->delayedOf(['search' => 'tea']);

        self::assertSame('A Pulse delayed messages query needs a `channel`, but the payload had none. Send {"channel": "orders", "search": "order-123", "page": 1, "perPage": 25}, taking the channel from `channels` of the Pulse snapshot.', $reply['message']);
    }

    public function test_a_search_that_is_not_text_is_refused(): void
    {
        $this->bootstrap();

        $reply = $this->delayedOf(['channel' => 'orders', 'search' => ['tea']]);

        self::assertSame('The `search` of a Pulse delayed messages query is `["tea"]`, but it must be text of at most 200 characters. Send {"channel": "orders", "search": "order-123", "page": 1, "perPage": 25}, or leave `search` out to list every delayed message.', $reply['message']);
    }

    public function test_a_page_below_one_is_refused(): void
    {
        $this->bootstrap();

        $reply = $this->delayedOf(['channel' => 'orders', 'page' => 0]);

        self::assertSame('The `page` of a Pulse delayed messages query is `0`, but pages start at 1. Send {"channel": "orders", "search": "order-123", "page": 1, "perPage": 25}.', $reply['message']);
    }

    public function test_more_than_twenty_five_messages_per_page_is_refused(): void
    {
        $this->bootstrap();

        $reply = $this->delayedOf(['channel' => 'orders', 'perPage' => 26]);

        self::assertSame('The `perPage` of a Pulse delayed messages query is `26`, but it must be a number from 1 to 25. Send a smaller `perPage`, or ask for the next `page`.', $reply['message']);
    }

    public function test_a_query_without_a_query_id_is_refused(): void
    {
        $this->bootstrap();

        $this->pulseService->getDistributedBus()->sendMessage('order_service', 'ecotone.pulse.channels.delayed', '{"channel": "orders"}', MediaType::APPLICATION_JSON, replyRoutingKey: 'ecotone.pulse.snapshot_received');
        $this->orderService->run('order_channel', ExecutionPollingMetadata::createWithTestingSetup());
        $this->pulseService->run('pulse_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame(
            "Service order_service was asked by Pulse for delayed messages without the query id in header `ecotone_pulse_query_id`, so Pulse could not match the result to its question. Send the request with metadata: ['ecotone_pulse_query_id' => '<unique id>'] on DistributedBus::sendMessage().",
            json_decode($this->pulse->snapshots[0], true, flags: JSON_THROW_ON_ERROR)['message'],
        );
    }

    public function test_a_query_from_a_service_other_than_the_pulse_service_is_refused(): void
    {
        $this->bootstrap();
        $this->place('tea', delayInMilliseconds: 60_000);
        $intruder = $this->bootstrapFlowTesting(
            extensionObjects: [
                SimpleMessageChannelBuilder::createQueueChannel('order_channel'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'order_service', channelName: 'order_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('intruder'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $intruder->getDistributedBus()->sendMessage('order_service', 'ecotone.pulse.channels.delayed', '{"channel": "orders"}', MediaType::APPLICATION_JSON, metadata: ['ecotone_pulse_query_id' => 'query-1'], replyRoutingKey: 'ecotone.pulse.query_result_received');
        $this->orderService->run('order_channel', ExecutionPollingMetadata::createWithTestingSetup(stopOnError: false));
        $this->pulseService->run('pulse_channel', ExecutionPollingMetadata::createWithTestingSetup());

        self::assertSame([], $this->pulse->queryResults);
    }

    public function test_a_channel_whose_table_is_missing_is_refused_naming_how_to_create_it(): void
    {
        $this->bootstrap();
        $this->orderService->getServiceFromContainer(DatabaseSetupManager::class)->drop('message_queue');

        $reply = $this->delayedOf(['channel' => 'orders']);

        self::assertStringContainsString("'enqueue' table required by the 'message_queue' feature does not exist", $reply['message']);
        $this->orderService->getServiceFromContainer(DatabaseSetupManager::class)->initialize('message_queue');
        self::assertSame(0, $this->delayedOf(['channel' => 'orders'])['total']);
    }

    private function place(string $order, ?int $delayInMilliseconds = null, array $metadata = []): void
    {
        $this->orderService->getGateway(CommandBus::class)->sendWithRouting('order.place', $order, metadata: [...$metadata, ...($delayInMilliseconds === null ? [] : [MessageHeaders::DELIVERY_DELAY => $delayInMilliseconds])]);
    }

    private function delayedOf(array $query): array
    {
        return $this->ask(json_encode($query, JSON_THROW_ON_ERROR));
    }

    private function ask(string $payload): array
    {
        $queryId = 'query-' . (count($this->pulse->queryResults) + 1);
        $this->pulseService->getDistributedBus()->sendMessage('order_service', 'ecotone.pulse.channels.delayed', $payload, MediaType::APPLICATION_JSON, metadata: ['ecotone_pulse_query_id' => $queryId], replyRoutingKey: 'ecotone.pulse.query_result_received');
        $this->orderService->run('order_channel', ExecutionPollingMetadata::createWithTestingSetup());
        $this->pulseService->run('pulse_channel', ExecutionPollingMetadata::createWithTestingSetup());
        self::assertArrayHasKey($queryId, $this->pulse->queryResults);

        return json_decode($this->pulse->queryResults[$queryId], true, flags: JSON_THROW_ON_ERROR);
    }

    private function bootstrap(): void
    {
        $this->orders = new class () {
            public array $placed = [];
            public bool $failing = false;

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                if ($this->failing) {
                    throw new RuntimeException("Order {$order} could not be placed");
                }
                $this->placed[] = $order;
            }

            #[Asynchronous('audit')]
            #[CommandHandler('order.audit', endpointId: 'order.audit.endpoint')]
            public function audit(string $order): void
            {
            }
        };
        $this->pulse = new class () {
            public array $snapshots = [];
            public array $queryResults = [];

            #[InternalHandler('ecotone.pulse.snapshot_received')]
            public function received(string $snapshot): void
            {
                $this->snapshots[] = $snapshot;
            }

            #[InternalHandler('ecotone.pulse.query_result_received')]
            public function queryResult(string $result, #[Header('ecotone_pulse_query_id')] string $queryId): void
            {
                $this->queryResults[$queryId] = $result;
            }
        };
        $channels = [SimpleMessageChannelBuilder::createQueueChannel('order_channel'), SimpleMessageChannelBuilder::createQueueChannel('pulse_channel')];
        $this->orderService = $this->bootstrapFlowTesting(
            classesToResolve: [$this->orders::class],
            containerOrAvailableServices: [$this->orders, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [
                ...$channels,
                DbalBackedMessageChannelBuilder::create('orders'),
                DbalBackedMessageChannelBuilder::create('audit'),
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ecotone_pulse', channelName: 'pulse_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('order_service')->withDefaultErrorChannel('errorChannel'),
                ErrorHandlerConfiguration::create('errorChannel', RetryTemplateBuilder::fixedBackOff(300_000)->maxRetries(1)),
                PulseConfiguration::createWithDefaults('ecotone_pulse'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            initialTime: new DateTimeImmutable('2026-10-20 12:00:00', new DateTimeZone('UTC')),
        );
        $this->pulseService = $this->bootstrapFlowTesting(
            classesToResolve: [$this->pulse::class],
            containerOrAvailableServices: [$this->pulse],
            extensionObjects: [
                ...$channels,
                DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'order_service', channelName: 'order_channel'),
                ServiceConfiguration::createWithDefaults()->withServiceName('ecotone_pulse'),
            ],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
