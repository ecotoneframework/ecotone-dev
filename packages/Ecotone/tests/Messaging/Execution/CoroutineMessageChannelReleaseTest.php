<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Execution;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\ExtensionObject\CoroutineMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\GlobalPollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Tracing\Span;
use Ecotone\Api\Tracing\SpanRecorder;
use Ecotone\Api\Tracing\TracingConfiguration;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\LicenceTesting;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Swoole\Coroutine;
use TypeError;

/**
 * licence Apache-2.0
 * @internal
 */
#[RequiresMethod(Coroutine::class, 'create')]
final class CoroutineMessageChannelReleaseTest extends TestCase
{
    public function test_a_message_that_fails_after_its_command_succeeded_does_not_fail_the_command_or_the_other_messages(): void
    {
        [$ecotone, $orders, $logger] = $this->bootstrap_orders([ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures')]);
        $orders->refuse = 2;
        $result = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$result): void {
            $result = $ecotone->getGateway(CommandBus::class)->sendWithRouting('orders.place', [1, 2, 3]);
        });

        $this->assertSame('placed 1, 2, 3', $result);
        $this->assertSame(1, $orders->attempts);
        $this->assertSame([1, 3], $orders->notified);
        $this->assertSame([[2, 'order 2 is refused', 'async']], $orders->failures);
        $this->assertSame([], $logger->lost);
    }

    public function test_an_error_of_php_in_an_interceptor_after_the_commit_is_kept_like_an_exception(): void
    {
        $interceptor = new class () {
            #[ChannelInterceptor('async')]
            public function check(int $order): void
            {
                throw new TypeError('wrong type');
            }
        };
        [$ecotone, $orders] = $this->bootstrap_orders([ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures')], [$interceptor]);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1]));

        $this->assertSame([[1, 'wrong type', 'async']], $orders->failures);
    }

    public function test_a_failed_message_keeps_its_own_ids_and_headers_on_the_error_channel_as_it_was_held(): void
    {
        $orders = new class () {
            public array $held = [];
            public array $failed = [];

            #[CommandHandler('orders.place')]
            public function place(int $order, #[Reference] CommandBus $bus): void
            {
                $bus->sendWithRouting(routingKey: 'order.notify', command: $order, metadata: ['tenant' => 'acme']);
            }

            #[ChannelInterceptor('async', changeHeaders: true, precedence: 2010)]
            public function record(#[Header(MessageHeaders::MESSAGE_ID)] string $id, #[Header(MessageHeaders::MESSAGE_CORRELATION_ID)] string $correlationId): array
            {
                $this->held = [$id, $correlationId];

                return ['before' => 'kept'];
            }

            #[ChannelInterceptor('async', changeHeaders: true, precedence: 5)]
            public function change(): array
            {
                return ['behind' => 'dropped'];
            }

            #[ChannelInterceptor('async')]
            public function refuse(): void
            {
                throw new RuntimeException('refused');
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.notify', endpointId: 'order.notify.endpoint')]
            public function notify(int $order): void
            {
            }

            #[InternalHandler('failures')]
            public function failed(#[Headers] array $headers): void
            {
                $this->failed = [$headers[MessageHeaders::MESSAGE_ID], $headers[MessageHeaders::MESSAGE_CORRELATION_ID], $headers['tenant'], $headers['before'] ?? null, $headers['behind'] ?? null];
            }
        };
        $ecotone = $this->bootstrap([$orders], [ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures')]);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', 1));

        $this->assertSame([...$orders->held, 'acme', 'kept', null], $orders->failed);
    }

    #[DataProvider('error_channels')]
    public function test_a_failed_message_goes_to_the_error_channel_of_the_channel_then_of_every_channel_then_of_the_application(array $extensionObjects, array $failures): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders($extensionObjects);
        $orders->refuse = 1;

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1]));

        $this->assertSame([[], []], [$orders->notified, $orders->failures]);
        $this->assertSame($failures, $orders->failuresOfOtherChannels);
    }

    public static function error_channels(): iterable
    {
        $ofTheApplication = ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures.of_the_application');
        $ofEveryChannel = GlobalPollableChannelConfiguration::createWithDefaults()->withErrorChannel('failures.of_every_channel');
        yield 'channel before every channel and application' => [[$ofTheApplication, $ofEveryChannel, PollableChannelConfiguration::createWithDefaults('async')->withErrorChannel('failures.of_the_channel')], ['of the channel']];
        yield 'every channel before application' => [[$ofTheApplication, $ofEveryChannel], ['of every channel']];
        yield 'every channel for a channel configured without an error channel' => [[$ofTheApplication, $ofEveryChannel, PollableChannelConfiguration::createWithDefaults('async')], ['of every channel']];
        yield 'application' => [[$ofTheApplication], ['of the application']];
        yield 'not that of the consumer of the channel' => [[PollingMetadata::create('async')->withErrorChannelName('failures.of_the_channel')], []];
    }

    public function test_a_failure_the_send_retries_gave_to_the_error_channel_of_the_channel_arrives_there_once(): void
    {
        $interceptor = new class () {
            #[ChannelInterceptor('async', precedence: -1)]
            public function check(int $order): void
            {
                throw new RuntimeException("order {$order} is refused");
            }
        };
        [$ecotone, $orders, $logger] = $this->bootstrap_orders([PollableChannelConfiguration::neverRetry('async')->withErrorChannel('failures')], [$interceptor]);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1]));

        $this->assertSame([[1, 'order 1 is refused', 'async']], $orders->failures);
        $this->assertSame([], $logger->lost);
    }

    public function test_a_failed_message_without_an_error_channel_is_logged_with_its_ids_and_without_payload_header_values_or_the_text_of_the_failure(): void
    {
        [$ecotone, $orders, $logger] = $this->bootstrap_orders([ServiceConfiguration::createWithDefaults()->withHeadersInLogContext(['tenant'])]);
        $orders->refuse = 4711;

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting(routingKey: 'orders.place', command: [1, 4711, 3], metadata: ['tenant' => 'acme', 'secret' => 'hidden-value']));

        $this->assertSame([1, 3], $orders->notified);
        $this->assertCount(1, $logger->lost);
        [$level, $message, $context] = $logger->lost[0];
        $this->assertSame('error', $level);
        $this->assertStringStartsWith('Coroutine message channel `async` lost a message, because sending it after its sender had succeeded failed with RuntimeException (code 17) in ' . __FILE__ . ':', $message);
        $this->assertStringEndsWith("The sender is not run again. No error channel is configured for a message the channel did not take. Set one for this channel with PollableChannelConfiguration::createWithDefaults('async')->withErrorChannel('failures'), for every channel with GlobalPollableChannelConfiguration::createWithDefaults()->withErrorChannel('failures') or for the application with ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures'), and connect it to a dead letter to keep such messages. The error channel of PollingMetadata or #[ErrorChannel] is only for a failing handler and is not used here.", $message);
        $this->assertSame([$orders->sent[4711][0], $orders->sent[4711][1], 'acme', 'async', RuntimeException::class, 17], [$context['message_id'], $context['correlation_id'], $context['tenant'], $context['channel'], $context['exception_class'], $context['exception_code']]);
        $logged = $message . json_encode($context);
        foreach (['4711', 'hidden-value', 'is refused'] as $value) {
            $this->assertStringNotContainsString($value, $logged);
        }
    }

    #[DataProvider('error_channels_that_keep_nothing')]
    public function test_a_failed_message_its_error_channel_cannot_keep_is_logged_and_the_next_one_is_sent(string $errorChannel, string $reason, array $extensionObjects = []): void
    {
        [$ecotone, $orders, $logger] = $this->bootstrap_orders([ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel($errorChannel), ...$extensionObjects]);
        $orders->refuse = 2;
        $result = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$result): void {
            $result = $ecotone->getGateway(CommandBus::class)->sendWithRouting('orders.place', [1, 2, 3]);
        });

        $this->assertSame(['placed 1, 2, 3', 1, [1, 3]], [$result, $orders->attempts, $orders->notified]);
        $this->assertCount(1, $logger->lost);
        $this->assertStringContainsString('failed with RuntimeException (code 17)', $logger->lost[0][1]);
        $this->assertStringContainsString($reason, $logger->lost[0][1]);
    }

    public static function error_channels_that_keep_nothing(): iterable
    {
        yield 'its handler fails' => ['failures.failing', 'Its error channel `failures.failing` failed with LogicException (code 18) in ' . __FILE__];
        yield 'it does not exist' => ['failures.missing', 'Its error channel `failures.missing` failed with '];
        yield 'it is the channel that failed' => ['async', 'It was sent to the error channel itself, so it is not sent there again.'];
        yield 'its handler sends to the failing channel again' => ['failures.sending_again', 'It was sent while another failed message was handled by error channel `failures.sending_again`, so it is not sent there again.'];
        yield 'it is a coroutine channel whose interceptor fails' => ['failing_async', 'Its error channel `failing_async` failed with LogicException (code 19)', [CoroutineMessageChannelBuilder::create('failing_async')]];
    }

    public function test_an_error_channel_that_is_an_asynchronous_channel_hands_the_failed_message_to_its_own_handler_like_every_failed_message(): void
    {
        foreach ([CoroutineMessageChannelBuilder::create('failures_async'), SimpleMessageChannelBuilder::createQueueChannel('failures_async')] as $errorChannel) {
            [$ecotone, $orders, $logger] = $this->bootstrap_orders([ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures_async'), $errorChannel]);
            $orders->refuse = 2;

            CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));
            if ($errorChannel instanceof SimpleMessageChannelBuilder) {
                $this->assertSame([1, 3], $orders->notified);
                $ecotone->run('failures_async', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            }

            $this->assertSame([[1, 2, 3], 1, []], [$orders->notified, $orders->attempts, $logger->lost]);
        }
    }

    public static function asynchronous_error_channels(): iterable
    {
        $ofItsOwn = PollingMetadata::create('failures_async')->withErrorChannelName('failures');
        foreach (['coroutine channel' => CoroutineMessageChannelBuilder::create('failures_async'), 'queue' => SimpleMessageChannelBuilder::createQueueChannel('failures_async')] as $kind => $errorChannel) {
            yield "{$kind} of the application" => [[$errorChannel, $ofItsOwn, ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures_async')], $kind === 'queue'];
            yield "{$kind} of the channel" => [[$errorChannel, $ofItsOwn, PollableChannelConfiguration::createWithDefaults('async')->withErrorChannel('failures_async')], $kind === 'queue'];
        }
    }

    #[DataProvider('asynchronous_error_channels')]
    public function test_a_message_the_channel_took_before_an_interceptor_failed_is_handled_once_and_logged_as_handled(array $extensionObjects, bool $isPolled): void
    {
        $recorder = new class () implements SpanRecorder {
            public function record(Span $span): void
            {
                if ($span->name === 'send async') {
                    throw new RuntimeException('recording failed', 21);
                }
            }
        };
        [$ecotone, $orders, $logger] = $this->bootstrap_orders([...$extensionObjects, TracingConfiguration::createWithDefaults()->withSpanRecorder('failing_recorder')], ['failing_recorder' => $recorder]);

        $this->placing_orders_consumed_from_the_error_channel($ecotone, $isPolled);

        $this->assertSame([[1, 2, 3], [], []], [$orders->notified, $orders->failures, $logger->lost]);
        $this->assertCount(3, $logger->handled);
        [$level, $message, $context] = $logger->handled[0];
        $this->assertSame(['error', $orders->sent[1][0], RuntimeException::class, 21], [$level, $context['message_id'], $context['exception_class'], $context['exception_code']]);
        $this->assertStringStartsWith('Coroutine message channel `async` took a message and handles it, but an interceptor of the channel failed after that with RuntimeException (code 21) in ' . __FILE__ . ':', $message);
        $this->assertStringEndsWith('The message goes to no error channel and needs no replay. Repair the interceptor.', $message);
    }

    private function placing_orders_consumed_from_the_error_channel(FlowTestSupport $ecotone, bool $isPolled): void
    {
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));
        if ($isPolled) {
            $ecotone->run('failures_async', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        }
    }

    public function test_every_interceptor_of_a_held_message_runs_once_in_the_order_of_its_position(): void
    {
        $orders = new class () {
            public array $steps = [];

            #[CommandHandler('orders.place')]
            public function place(array $orders, #[Reference] CommandBus $bus): void
            {
                foreach ($orders as $order) {
                    $bus->sendWithRouting('order.notify', $order);
                }
                $this->steps[] = 'placed';
            }

            #[ChannelInterceptor('asyn*', precedence: 3000)]
            public function of_the_pattern_above(int $order): void
            {
                $this->steps[] = "pattern 3000 of {$order}";
            }

            #[ChannelInterceptor('asyn*', precedence: -5)]
            public function of_the_pattern_below(int $order): void
            {
                $this->steps[] = "pattern -5 of {$order}";
            }

            #[ChannelInterceptor('async', precedence: 2002)]
            public function above(int $order): void
            {
                $this->steps[] = "2002 of {$order}";
            }

            #[ChannelInterceptor('async', precedence: 2001)]
            public function beside(int $order): void
            {
                $this->steps[] = "2001 of {$order}";
            }

            #[ChannelInterceptor('async')]
            public function default(int $order): void
            {
                $this->steps[] = "1 of {$order}";
            }

            #[ChannelInterceptor('async', precedence: 0)]
            public function zero(int $order): void
            {
                $this->steps[] = "0 of {$order}";
            }

            #[ChannelInterceptor('async', precedence: -1)]
            public function below(int $order): void
            {
                $this->steps[] = "-1 of {$order}";
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.notify', endpointId: 'order.notify.endpoint')]
            public function notify(int $order): void
            {
                $this->steps[] = "handled {$order}";
            }
        };
        $ecotone = $this->bootstrap([$orders]);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2]));

        $steps = array_count_values($orders->steps);
        $this->assertSame(array_fill_keys($orders->steps, 1), $steps);
        $this->assertCount(17, $steps);
        $placedAt = array_search(needle: 'placed', haystack: $orders->steps, strict: true);
        $this->assertSame(['pattern 3000 of 1', 'pattern -5 of 1', '2002 of 1'], array_slice(array: $orders->steps, offset: 0, length: 3));
        $this->assertContains('2002 of 2', array_slice(array: $orders->steps, offset: 0, length: $placedAt));
        $this->assertSame(['1 of 1', '0 of 1', '-1 of 1'], array_values(array_intersect(array_slice($orders->steps, $placedAt), ['2002 of 1', 'pattern 3000 of 1', 'pattern -5 of 1', '1 of 1', '0 of 1', '-1 of 1'])));
        $this->assertSame(['handled 1', 'handled 2'], array_slice($orders->steps, -2));
    }

    public function test_an_interceptor_in_front_of_the_holding_that_fails_still_fails_the_command_and_sends_nothing(): void
    {
        $interceptor = new class () {
            #[ChannelInterceptor('async', precedence: 2010)]
            public function check(int $order): void
            {
                if ($order === 2) {
                    throw new RuntimeException("order {$order} is refused");
                }
            }
        };
        [$ecotone, $orders] = $this->bootstrap_orders([ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures')], [$interceptor]);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$failure): void {
            try {
                $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]);
            } catch (RuntimeException $exception) {
                $failure = $exception->getMessage();
            }
        });

        $this->assertSame(['order 2 is refused', [], []], [$failure, $orders->notified, $orders->failures]);
    }

    #[DataProvider('unreadable_headers')]
    public function test_a_header_an_interceptor_sets_after_the_commit_that_cannot_be_read_is_kept_on_the_error_channel(string $header, mixed $value): void
    {
        $interceptor = new class ($header, $value) {
            public function __construct(private string $header, private mixed $value)
            {
            }

            #[ChannelInterceptor('async', changeHeaders: true)]
            public function change(int $order): array
            {
                return $order === 2 ? [$this->header => $this->value] : [];
            }
        };
        [$ecotone, $orders, $logger] = $this->bootstrap_orders([ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures')], [$interceptor]);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));

        $this->assertSame([[1, 3], 1, []], [$orders->notified, count($orders->failures), $logger->lost]);
        $this->assertSame(2, $orders->failures[0][0]);
        $this->assertStringStartsWith("Coroutine message channel `async` cannot take a message whose `{$header}` header is ", $orders->failures[0][1]);
        $this->assertSame([MessagingErrorCode::HeaderValueOfWrongType->value], $orders->failureCodes);
    }

    public static function unreadable_headers(): iterable
    {
        yield 'delay' => [MessageHeaders::DELIVERY_DELAY, 'abc'];
        yield 'priority' => [MessageHeaders::PRIORITY, NAN];
    }

    public function test_messages_of_nested_commands_are_sent_after_the_outermost_one_and_a_failed_one_stops_none_of_them(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders([ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures')]);
        $orders->refuse = 2;

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place.nested', [2, 3]));

        $this->assertSame([[0, 3], [[2, 'order 2 is refused', 'async']]], [$orders->notified, $orders->failures]);
    }

    public function test_failures_of_two_senders_running_at_once_are_kept_apart(): void
    {
        [$ecotone, $orders, $logger] = $this->bootstrap_orders([ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures.waiting')]);
        $orders->refuse = 2;

        CoroutineTesting::runAtOnce(
            static fn () => $ecotone->sendCommandWithRouting('orders.place', [2, 1]),
            static fn () => $ecotone->sendCommandWithRouting('orders.place', [2, 3]),
        );

        sort($orders->notified);
        $this->assertSame([[1, 3], 2, []], [$orders->notified, count($orders->failures), $logger->lost]);
    }

    private function bootstrap_orders(array $extensionObjects = [], array $services = []): array
    {
        $logger = new class () extends AbstractLogger {
            public array $lost = [];
            public array $handled = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if (str_contains((string) $message, 'lost a message')) {
                    $this->lost[] = [(string) $level, (string) $message, $context];
                }
                if (str_contains((string) $message, 'took a message and handles it')) {
                    $this->handled[] = [(string) $level, (string) $message, $context];
                }
            }
        };
        $orders = new class () {
            public ?int $refuse = null;
            public int $attempts = 0;
            public array $sent = [];
            public array $notified = [];
            public array $failures = [];
            public array $failureCodes = [];
            public array $failuresOfOtherChannels = [];

            #[CommandHandler('orders.place')]
            public function place(array $orders, #[Reference] CommandBus $bus): string
            {
                $this->attempts++;
                foreach ($orders as $order) {
                    $bus->sendWithRouting('order.notify', $order);
                }

                return 'placed ' . implode(', ', $orders);
            }

            #[CommandHandler('orders.place.nested')]
            public function place_nested(array $orders, #[Reference] CommandBus $bus): void
            {
                $bus->sendWithRouting('orders.place', $orders);
                $bus->sendWithRouting('order.notify', 0);
            }

            #[ChannelInterceptor('async')]
            public function check(int $order, #[Header(MessageHeaders::MESSAGE_ID)] string $id, #[Header(MessageHeaders::MESSAGE_CORRELATION_ID)] string $correlationId): void
            {
                $this->sent[$order] = [$id, $correlationId];
                if ($order === $this->refuse) {
                    throw new RuntimeException("order {$order} is refused", 17);
                }
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.notify', endpointId: 'order.notify.endpoint')]
            public function notify(int $order): void
            {
                $this->notified[] = $order;
                sort($this->notified);
            }

            #[InternalHandler('failures')]
            public function failed(int $order, #[Header(ErrorContext::EXCEPTION_MESSAGE)] string $failure, #[Header(ErrorContext::EXCEPTION_CODE)] int $code, #[Header(MessageHeaders::POLLED_CHANNEL_NAME)] string $channel): void
            {
                $this->failures[] = [$order, $failure, $channel];
                $this->failureCodes[] = $code;
            }

            #[InternalHandler('failures.waiting')]
            public function failed_waiting(int $order, #[Reference] CommandBus $bus): void
            {
                (new Coroutine\Channel(1))->pop(0.01);
                $this->failures[] = $order;
            }

            #[InternalHandler('failures.of_the_channel')]
            public function failed_of_the_channel(): void
            {
                $this->failuresOfOtherChannels[] = 'of the channel';
            }

            #[InternalHandler('failures.of_every_channel')]
            public function failed_of_every_channel(): void
            {
                $this->failuresOfOtherChannels[] = 'of every channel';
            }

            #[InternalHandler('failures.of_the_application')]
            public function failed_of_the_application(): void
            {
                $this->failuresOfOtherChannels[] = 'of the application';
            }

            #[InternalHandler('failures.failing')]
            public function failed_failing(): void
            {
                throw new LogicException('error handler failed', 18);
            }

            #[InternalHandler('failures.sending_again')]
            public function failed_sending_again(int $order, #[Reference] CommandBus $bus): void
            {
                $bus->sendWithRouting('order.notify', $order);
            }

            #[ChannelInterceptor('failing_async')]
            public function fail_on_the_error_channel(): void
            {
                throw new LogicException('error channel refuses', 19);
            }
        };

        return [$this->bootstrap([$orders, 'logger' => $logger, ...$services], $extensionObjects), $orders, $logger];
    }

    private function bootstrap(array $services, array $extensionObjects = []): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting([], $services, extensionObjects: [CoroutineMessageChannelBuilder::create('async')->withCoroutines(1), ...$extensionObjects], licenceKey: LicenceTesting::VALID_LICENCE);
    }
}
