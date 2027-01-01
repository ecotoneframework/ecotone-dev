<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Channel;

use DateTimeImmutable;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Distributed;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class HeadersOfBatchTest extends TestCase
{
    public static function sends(): iterable
    {
        foreach (self::channels() as $kind => $channel) {
            yield "sent outside a handler over {$kind}" => ['order.place', true, $channel];
            yield "sent outside a handler without collecting over {$kind}" => ['order.place', false, $channel];
            yield "sent inside a handler over {$kind}" => ['order.placeFromHandler', true, $channel];
            yield "sent inside a handler without collecting over {$kind}" => ['order.placeFromHandler', false, $channel];
        }
    }

    /**
     * @return array<string, MessageChannelBuilder>
     */
    private static function channels(): array
    {
        return [
            'a queue' => SimpleMessageChannelBuilder::createQueueChannel('orders'),
            'a queue inside a dynamic channel' => DynamicMessageChannelBuilder::createRoundRobin('orders', ['stored_orders'])->withInternalChannels([SimpleMessageChannelBuilder::createQueueChannel('stored_orders')]),
        ];
    }

    #[DataProvider('sends')]
    public function test_every_entry_reaches_the_handler_with_the_headers_of_the_batch_under_its_own(string $routingKey, bool $collecting, MessageChannelBuilder $channel): void
    {
        [$ecotone, $orders] = $this->shop($channel, $collecting);

        $ecotone->sendCommandWithRouting(
            routingKey: $routingKey,
            command: BatchMessage::constructEmpty()->append('milk')->append('bread', ['priorityOfCustomer' => 'low']),
            metadata: ['priorityOfCustomer' => 'high', 'userId' => '12', MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-1'],
        );
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame(['milk', 'bread'], array_column($orders->handled, 0));
        $headers = array_column($orders->handled, 1);
        self::assertSame(['high', 'low'], array_column($headers, 'priorityOfCustomer'));
        self::assertSame(['12', '12'], array_column($headers, 'userId'));
        self::assertSame(['correlation-1', 'correlation-1'], array_column($headers, MessageHeaders::MESSAGE_CORRELATION_ID));
        self::assertNotSame($headers[0][MessageHeaders::MESSAGE_ID], $headers[1][MessageHeaders::MESSAGE_ID]);
    }

    public static function delays(): iterable
    {
        yield 'milliseconds' => [5000];
        yield 'a duration' => [Duration::seconds(5)];
        yield 'a point in time' => [new DateTimeImmutable('2026-01-01 12:00:05')];
    }

    #[DataProvider('delays')]
    public function test_delay_of_the_batch_delays_every_entry_that_gives_none(int|Duration|DateTimeImmutable $delay): void
    {
        [$ecotone, $orders] = $this->shop(SimpleMessageChannelBuilder::createQueueChannel('orders'));

        $ecotone->sendCommandWithRouting(
            routingKey: 'order.place',
            command: BatchMessage::constructEmpty()->append('milk')->append('bread', [MessageHeaders::DELIVERY_DELAY => 20000]),
            metadata: [MessageHeaders::DELIVERY_DELAY => $delay],
        );
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame([], $orders->handled);

        $ecotone->advanceTimeBy(Duration::seconds(6));
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame(['milk'], array_column($orders->handled, 0));

        $ecotone->advanceTimeBy(Duration::seconds(20));
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        self::assertSame(['milk', 'bread'], array_column($orders->handled, 0));
    }

    public static function outboxes(): iterable
    {
        yield 'without an outbox' => [false];
        yield 'through an outbox' => [true];
    }

    #[DataProvider('outboxes')]
    public function test_batch_over_the_distributed_bus_is_handled_entry_by_entry_by_the_other_service(bool $throughOutbox): void
    {
        $channel = SimpleMessageChannelBuilder::createQueueChannel('tickets');
        $tickets = new class () {
            public array $handled = [];

            #[Distributed]
            #[CommandHandler('ticket.register')]
            public function register(string $ticket, #[Headers] array $headers): void
            {
                $this->handled[] = [$ticket, $headers['userId'] ?? null, $headers[DistributedBusHeader::DISTRIBUTED_TARGET_TENANT] ?? null];
            }
        };
        $serviceMap = DistributedServiceMap::initialize()->withCommandMapping(targetServiceName: 'ticket_service', channelName: 'tickets');
        $sender = $this->service(
            serviceName: 'billing',
            handlers: [],
            extensionObjects: $throughOutbox
                ? [$channel, SimpleMessageChannelBuilder::createQueueChannel('outbox'), $serviceMap->withAsynchronousChannel('outbox')]
                : [$channel, $serviceMap],
        );
        $receiver = $this->service(serviceName: 'ticket_service', handlers: [$tickets], extensionObjects: [$channel]);

        $sender->getDistributedBus()->convertAndSendCommand(
            targetServiceName: 'ticket_service',
            routingKey: 'ticket.register',
            command: BatchMessage::constructEmpty()->append('printer')->append('scanner', [DistributedBusHeader::DISTRIBUTED_TARGET_TENANT => 'north']),
            metadata: ['userId' => '12'],
            targetTenant: 'south',
        );
        if ($throughOutbox) {
            $sender->run('outbox', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        }
        $receiver->run('tickets', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame([['printer', '12', 'south'], ['scanner', '12', 'north']], $tickets->handled);
    }

    public function test_batch_that_names_no_handler_gives_its_entries_no_headers(): void
    {
        $orders = new class () {
            public array $handled = [];

            #[CommandHandler('order.placeAll', outputChannelName: 'batched')]
            public function placeAll(): BatchMessage
            {
                return BatchMessage::constructEmpty()->append('milk')->append('bread', ['own' => 'yes']);
            }

            #[InternalHandler('batched', endpointId: 'batched.endpoint')]
            public function place(string $order, #[Headers] array $headers): void
            {
                $this->handled[] = [$order, $headers['userId'] ?? null, $headers['own'] ?? null];
            }
        };
        $ecotone = $this->service(serviceName: 'shop', handlers: [$orders], extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('batched')]);

        $ecotone->sendCommandWithRouting(routingKey: 'order.placeAll', command: '', metadata: ['userId' => '12']);
        $ecotone->run('batched.endpoint', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        self::assertSame([['milk', null, null], ['bread', null, 'yes']], $orders->handled);
    }

    private function shop(MessageChannelBuilder $channel, bool $collecting = true): array
    {
        $orders = new class () {
            public array $handled = [];

            #[CommandHandler('order.placeFromHandler')]
            public function placeFromHandler(BatchMessage $orders, CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('order.place', $orders);
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order, #[Headers] array $headers): void
            {
                $this->handled[] = [$order, $headers];
            }
        };

        return [$this->service(serviceName: 'shop', handlers: [$orders], extensionObjects: [
            $channel,
            ...($collecting ? [] : [PollableChannelConfiguration::neverRetry('orders')->withCollector(false)]),
        ]), $orders];
    }

    private function service(string $serviceName, array $handlers, array $extensionObjects): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: array_map(static fn (object $handler): string => $handler::class, $handlers),
            containerOrAvailableServices: $handlers,
            extensionObjects: [...$extensionObjects, ServiceConfiguration::createWithDefaults()->withServiceName($serviceName)],
            enabledModules: [],
            initialTime: new DateTimeImmutable('2026-01-01 12:00:00'),
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }
}
