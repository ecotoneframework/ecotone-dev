<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Unit\Channel\ErrorChannel;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Payload;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\ChannelRefusingSends;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\StubLogger;
use Fiber;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use stdClass;
use Stringable;
use Swoole\Coroutine;
use WeakReference;

/**
 * licence Apache-2.0
 * @internal
 */
final class ErrorChannelKeepsHeadersOfFailedSendTest extends TestCase
{
    public function test_error_message_of_a_failed_send_has_the_headers_the_mapping_left_out(): void
    {
        $ecotone = $this->bootstrapShop(failedSends: 100, headerMapping: 'tenant');

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: [
            MessageHeaders::MESSAGE_ID => 'command-id',
            MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-id',
            'tenant' => 'acme',
            'secret' => 'left-out',
        ]);

        $headers = $this->failedHeaders($ecotone)[0];
        self::assertSame('acme', $headers['tenant']);
        self::assertSame('left-out', $headers['secret']);
        self::assertSame('correlation-id', $headers[MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertSame('command-id', $headers[MessageHeaders::PARENT_MESSAGE_ID]);
        self::assertNotSame('command-id', $headers[MessageHeaders::MESSAGE_ID]);
        self::assertSame('orders', $headers[MessageHeaders::POLLED_CHANNEL_NAME]);
    }

    public function test_error_message_keeps_the_converted_payload_with_its_content_type_and_type_id(): void
    {
        $ecotone = $this->bootstrapShop(failedSends: 100, headerMapping: 'tenant');

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['secret' => 'left-out']);

        $failed = $ecotone->sendQueryWithRouting('failed.messages')[0];
        self::assertSame(addslashes(serialize(new ErrorChannelOrderPlaced('espresso'))), $failed->getPayload());
        self::assertSame(MediaType::APPLICATION_X_PHP_SERIALIZED, $failed->getHeaders()->get(MessageHeaders::CONTENT_TYPE));
        self::assertSame(ErrorChannelOrderPlaced::class, $failed->getHeaders()->get(MessageHeaders::TYPE_ID));
    }

    public function test_headers_belonging_to_the_received_message_are_not_brought_back(): void
    {
        $shop = new class () {
            private array $failed = [];

            #[Asynchronous('intake')]
            #[CommandHandler('order.receive', endpointId: 'order.receive.endpoint', outputChannelName: 'order.process')]
            public function receive(string $order): string
            {
                return $order;
            }

            #[Asynchronous('orders')]
            #[InternalHandler('order.process', endpointId: 'order.process.endpoint')]
            public function process(string $order): void
            {
            }

            #[InternalHandler('failed_orders')]
            public function failed(Message $message): void
            {
                $this->failed[] = $message->getHeaders()->headers();
            }

            #[QueryHandler('failed.headers')]
            public function failedHeaders(): array
            {
                return $this->failed;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shop::class],
            containerOrAvailableServices: [$shop],
            extensionObjects: [SimpleMessageChannelBuilder::createQueueChannel('intake'), ...$this->failingOrdersChannel(failedSends: 100, headerMapping: 'tenant')],
            enabledModules: [],
        );

        $ecotone->sendCommandWithRouting('order.receive', 'espresso', metadata: ['secret' => 'left-out']);
        $ecotone->run('intake');

        $headers = $this->failedHeaders($ecotone)[0];
        self::assertSame('left-out', $headers['secret']);
        self::assertSame('orders', $headers[MessageHeaders::POLLED_CHANNEL_NAME]);
        self::assertArrayNotHasKey(MessageHeaders::CONSUMER_ACK_HEADER_LOCATION, $headers);
        self::assertArrayNotHasKey(MessageHeaders::CONSUMER_POLLING_METADATA, $headers);
        self::assertArrayNotHasKey(MessageHeaders::REPLY_CHANNEL, $headers);
    }

    public function test_receiver_gets_only_mapped_headers_when_a_send_retry_succeeds(): void
    {
        $ecotone = $this->bootstrapShop(failedSends: 2, headerMapping: 'tenant');

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['tenant' => 'acme', 'secret' => 'left-out']);
        $ecotone->run('orders');

        self::assertSame([], $this->failedHeaders($ecotone));
        $received = $ecotone->sendQueryWithRouting('received.headers')[0];
        self::assertSame('acme', $received['tenant']);
        self::assertArrayNotHasKey('secret', $received);
        self::assertArrayNotHasKey(MessageHeaders::PARENT_MESSAGE_ID, $received);
    }

    public function test_channel_without_a_mapping_keeps_every_header_as_before(): void
    {
        $ecotone = $this->bootstrapShop(failedSends: 100, headerMapping: null);

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: [
            MessageHeaders::MESSAGE_ID => 'command-id',
            MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-id',
            'secret' => 'sent',
            'unconvertible' => new stdClass(),
        ]);

        $headers = $this->failedHeaders($ecotone)[0];
        self::assertSame('sent', $headers['secret']);
        self::assertSame('correlation-id', $headers[MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertSame('command-id', $headers[MessageHeaders::PARENT_MESSAGE_ID]);
        self::assertArrayNotHasKey('unconvertible', $headers);
    }

    public function test_each_of_two_failed_messages_has_its_own_headers(): void
    {
        $ecotone = $this->bootstrapShop(failedSends: 100, headerMapping: 'tenant');

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['secret' => 'first', 'only_first' => 'yes']);
        $ecotone->sendCommandWithRouting('order.place', 'latte', metadata: ['secret' => 'second']);

        [$first, $second] = $this->failedHeaders($ecotone);
        self::assertSame('first', $first['secret']);
        self::assertSame('second', $second['secret']);
        self::assertArrayNotHasKey('only_first', $second);
    }

    public function test_two_interleaved_executions_keep_their_own_headers(): void
    {
        $ecotone = $this->bootstrapShop(failedSends: 100, headerMapping: 'tenant');
        $send = static fn (string $order): Fiber => new Fiber(fn () => $ecotone->sendCommandWithRouting('order.place_interleaved', $order, metadata: ['secret' => 'secret of ' . $order]));
        $first = $send('espresso');
        $second = $send('latte');

        $first->start();
        $second->start();
        $first->resume();
        $second->resume();

        $secretOfOrder = [];
        foreach ($ecotone->sendQueryWithRouting('failed.messages') as $failed) {
            $secretOfOrder[unserialize(stripslashes($failed->getPayload()))->order] = $failed->getHeaders()->get('secret');
        }
        self::assertSame(['espresso' => 'secret of espresso', 'latte' => 'secret of latte'], $secretOfOrder);
    }

    #[RequiresMethod(Coroutine::class, 'create')]
    public function test_two_coroutines_keep_their_own_headers(): void
    {
        $ecotone = $this->bootstrapShop(failedSends: 100, headerMapping: 'tenant');

        CoroutineTesting::runAtOnce(
            fn () => $ecotone->sendCommandWithRouting('order.place_slowly', 'espresso', metadata: ['secret' => 'secret of espresso']),
            fn () => $ecotone->sendCommandWithRouting('order.place_slowly', 'latte', metadata: ['secret' => 'secret of latte']),
        );

        $secretOfOrder = [];
        foreach ($ecotone->sendQueryWithRouting('failed.messages') as $failed) {
            $secretOfOrder[unserialize(stripslashes($failed->getPayload()))->order] = $failed->getHeaders()->get('secret');
        }
        ksort($secretOfOrder);
        self::assertSame(['espresso' => 'secret of espresso', 'latte' => 'secret of latte'], $secretOfOrder);
    }

    public function test_left_out_header_is_released_once_the_message_is_sent_while_it_waits_in_the_channel(): void
    {
        $ecotone = $this->bootstrapShop(failedSends: 0, headerMapping: 'tenant');
        $session = new stdClass();
        $reference = WeakReference::create($session);

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['session' => $session]);
        $ecotone->discardRecordedMessages();
        unset($session);
        gc_collect_cycles();

        self::assertNull($reference->get());
        $ecotone->run('orders');
        self::assertCount(1, $ecotone->sendQueryWithRouting('received.headers'));
    }

    public function test_left_out_header_does_not_reach_the_logs(): void
    {
        $logger = new class () extends AbstractLogger {
            public array $lines = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->lines[] = [(string) $message, $context];
            }
        };
        $ecotone = $this->bootstrapShop(
            failedSends: 100,
            headerMapping: 'tenant',
            services: ['logger' => $logger],
            extensionObjects: [ServiceConfiguration::createWithDefaults()->withHeadersInLogContext(['secret'])],
        );

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['tenant' => 'acme', 'secret' => 'left-out']);

        self::assertSame('left-out', $this->failedHeaders($ecotone)[0]['secret']);
        $linesOfFailedSend = array_values(array_filter($logger->lines, fn (array $line): bool => str_contains($line[0], 'Error Channel')));
        self::assertCount(2, $linesOfFailedSend);
        self::assertArrayNotHasKey('secret', $linesOfFailedSend[0][1]);
        self::assertArrayNotHasKey('secret', $linesOfFailedSend[1][1]);
    }

    public function test_left_out_header_whose_converter_fails_is_dropped_alone_and_logged_by_name_only(): void
    {
        $converter = new class () {
            #[Converter]
            public function toText(ErrorChannelSession $session): string
            {
                throw new RuntimeException('can not read ' . $session->token);
            }
        };
        $logger = StubLogger::create();
        $ecotone = $this->bootstrapShop(failedSends: 100, headerMapping: 'tenant', services: ['logger' => $logger, $converter], classes: [$converter::class]);

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['secret' => 'left-out', 'session' => new ErrorChannelSession('token-value')]);

        $headers = $this->failedHeaders($ecotone)[0];
        self::assertSame('left-out', $headers['secret']);
        self::assertArrayNotHasKey('session', $headers);
        $this->assertHeaderLoggedOnceByNameOnly($logger, 'session', 'token-value');
    }

    public function test_left_out_header_that_can_not_be_stored_is_dropped_alone_and_logged_by_name_only(): void
    {
        $logger = StubLogger::create();
        $ecotone = $this->bootstrapShop(failedSends: 100, headerMapping: 'tenant', services: ['logger' => $logger]);

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['secret' => 'left-out', 'limit' => INF]);

        $headers = $this->failedHeaders($ecotone)[0];
        self::assertSame('left-out', $headers['secret']);
        self::assertArrayNotHasKey('limit', $headers);
        $this->assertHeaderLoggedOnceByNameOnly($logger, 'limit', 'INF');
    }

    public function test_delayed_retries_behind_a_failed_send_send_only_mapped_headers_and_bring_the_left_out_ones_to_the_dead_letter(): void
    {
        $ecotone = $this->bootstrapWithDelayedRetries(ChannelRefusingSends::always('orders'));

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['tenant' => 'acme', 'secret' => 'left-out', MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-id']);

        $dead = $this->failedHeaders($ecotone);
        self::assertCount(1, $dead);
        self::assertSame('acme', $dead[0]['tenant']);
        self::assertSame('left-out', $dead[0]['secret']);
        self::assertSame('correlation-id', $dead[0][MessageHeaders::MESSAGE_CORRELATION_ID]);
    }

    public function test_receiver_gets_only_mapped_headers_when_a_delayed_retry_of_a_failed_send_succeeds(): void
    {
        $ecotone = $this->bootstrapWithDelayedRetries(ChannelRefusingSends::forFirst(2, 'orders'));

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['tenant' => 'acme', 'secret' => 'left-out']);
        $ecotone->run('orders');

        self::assertSame([], $this->failedHeaders($ecotone));
        $received = $ecotone->sendQueryWithRouting('received.headers');
        self::assertSame(['acme'], array_column($received, 'tenant'));
        self::assertArrayNotHasKey('secret', $received[0]);
    }

    public function test_event_published_by_a_handler_of_the_error_channel_keeps_the_correlation_id_and_the_left_out_header(): void
    {
        $shop = new class () {
            private array $reported = [];

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
            }

            #[InternalHandler('failed_orders')]
            public function failed(Message $message, EventBus $eventBus): void
            {
                $eventBus->publishWithRouting('order.failed', 'espresso');
            }

            #[EventHandler('order.failed')]
            public function onFailed(string $order, Message $message): void
            {
                $this->reported[] = $message->getHeaders()->headers();
            }

            #[QueryHandler('failed.headers')]
            public function reportedHeaders(): array
            {
                return $this->reported;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shop::class],
            containerOrAvailableServices: [$shop],
            extensionObjects: $this->failingOrdersChannel(failedSends: 100, headerMapping: 'tenant'),
            enabledModules: [],
        );

        $ecotone->sendCommandWithRouting('order.place', 'espresso', metadata: ['tenant' => 'acme', 'secret' => 'left-out', MessageHeaders::MESSAGE_ID => 'command-id', MessageHeaders::MESSAGE_CORRELATION_ID => 'correlation-id']);

        $reported = $this->failedHeaders($ecotone);
        self::assertCount(1, $reported);
        self::assertSame('correlation-id', $reported[0][MessageHeaders::MESSAGE_CORRELATION_ID]);
        self::assertSame('command-id', $reported[0][MessageHeaders::PARENT_MESSAGE_ID]);
        self::assertSame('acme', $reported[0]['tenant']);
        self::assertSame('left-out', $reported[0]['secret']);
    }

    private function bootstrapWithDelayedRetries(ChannelRefusingSends $channel): FlowTestSupport
    {
        return $this->bootstrapShop(failedSends: 0, headerMapping: null, extensionObjects: [
            SimpleMessageChannelBuilder::create('orders', $channel)->withHeaderMapping('tenant'),
            PollableChannelConfiguration::neverRetry('orders')->withErrorChannel('errorChannel'),
            ErrorHandlerConfiguration::createWithDeadLetterChannel('errorChannel', RetryTemplateBuilder::fixedBackOff(1)->maxRetries(2), 'failed_orders'),
        ], withFailingOrdersChannel: false);
    }

    private function assertHeaderLoggedOnceByNameOnly(StubLogger $logger, string $headerName, string $value): void
    {
        $lines = [...$logger->getError(), ...$logger->getInfo()];
        self::assertCount(1, array_filter($lines, fn (string $line): bool => str_contains($line, "`{$headerName}`")));
        self::assertCount(1, array_filter($lines, fn (string $line): bool => str_contains($line, "`{$headerName}`") && str_contains($line, '`orders`')));
        self::assertStringNotContainsString($value, implode("\n", $lines));
    }

    private function failedHeaders(FlowTestSupport $ecotone): array
    {
        return $ecotone->sendQueryWithRouting('failed.headers');
    }

    private function failingOrdersChannel(int $failedSends, ?string $headerMapping): array
    {
        $channel = SimpleMessageChannelBuilder::create('orders', ChannelRefusingSends::forFirst($failedSends, 'orders'));

        return [
            $headerMapping === null ? $channel : $channel->withHeaderMapping($headerMapping),
            PollableChannelConfiguration::create('orders', RetryTemplateBuilder::fixedBackOff(1)->maxRetries(3))->withErrorChannel('failed_orders'),
        ];
    }

    private function bootstrapShop(int $failedSends, ?string $headerMapping, array $services = [], array $classes = [], array $extensionObjects = [], bool $withFailingOrdersChannel = true): FlowTestSupport
    {
        $shop = new class () {
            private array $failed = [];
            private array $received = [];

            #[CommandHandler('order.place')]
            public function place(string $order, EventBus $eventBus): void
            {
                $eventBus->publish(new ErrorChannelOrderPlaced($order));
            }

            #[CommandHandler('order.place_slowly')]
            public function placeSlowly(string $order, EventBus $eventBus): void
            {
                $eventBus->publish(new ErrorChannelOrderPlaced($order));
                usleep(50_000);
            }

            #[CommandHandler('order.place_interleaved')]
            public function placeInterleaved(string $order, EventBus $eventBus): void
            {
                $eventBus->publish(new ErrorChannelOrderPlaced($order));
                Fiber::suspend();
            }

            #[Asynchronous('orders')]
            #[EventHandler(endpointId: 'order.placed.endpoint')]
            public function onPlaced(#[Payload] ErrorChannelOrderPlaced $event, Message $message): void
            {
                $this->received[] = $message->getHeaders()->headers();
            }

            #[InternalHandler('failed_orders')]
            public function failed(Message $message): void
            {
                $this->failed[] = $message;
            }

            #[QueryHandler('failed.messages')]
            public function failedMessages(): array
            {
                return $this->failed;
            }

            #[QueryHandler('failed.headers')]
            public function failedHeaders(): array
            {
                return array_map(fn (Message $message): array => $message->getHeaders()->headers(), $this->failed);
            }

            #[QueryHandler('received.headers')]
            public function receivedHeaders(): array
            {
                return $this->received;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$shop::class, ...$classes],
            containerOrAvailableServices: [$shop, ...$services],
            extensionObjects: [...($withFailingOrdersChannel ? $this->failingOrdersChannel(failedSends: $failedSends, headerMapping: $headerMapping) : []), ...$extensionObjects],
            enabledModules: [],
        );
    }
}

final class ErrorChannelOrderPlaced
{
    public function __construct(public string $order)
    {
    }
}

final class ErrorChannelSession
{
    public function __construct(public string $token)
    {
    }
}
