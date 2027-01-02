<?php

declare(strict_types=1);

namespace Test\Ecotone\Messaging\Execution;

use Closure;
use DateInterval;
use DateTime;
use DateTimeImmutable;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\Collected;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\Delayed;
use Ecotone\Api\Attribute\DelayedRetry;
use Ecotone\Api\Attribute\ErrorChannel;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Gathered;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\OnConsumerStop;
use Ecotone\Api\Attribute\Priority;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\Saga;
use Ecotone\Api\Attribute\ServiceContext;
use Ecotone\Api\Attribute\Splitter;
use Ecotone\Api\Attribute\TimeToLive;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\ExtensionObject\CoroutineMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Gateway\GatheredGroups;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\CollectedMessages;
use Ecotone\Api\Messaging\CollectedReleaseReason;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\GatheredParts;
use Ecotone\Api\Messaging\GatheredReleaseReason;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Messaging\RejectMessageException;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\FromTaggedStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionBackfill;
use Ecotone\Api\Projecting\ProjectionRebuild;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Api\Scheduling\SleepInterface;
use Ecotone\Api\Tracing\TracingConfiguration;
use Ecotone\Api\Tracing\TracingLevel;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\LicenceTesting;
use Fiber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Swoole\Coroutine;
use Swoole\Event;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
#[RequiresMethod(Coroutine::class, 'create')]
final class CoroutineMessageChannelTest extends TestCase
{
    private const BATCH_REFUSED = "Coroutine message channel `async` cannot take a BatchMessage, because it holds and starts every message on its own, with its own delay and priority. Send the entries one by one: foreach (\$batchMessage->entries as \$entry) { \$commandBus->sendWithRouting('<routing key>', \$entry['payload'], metadata: \$entry['headers']); }. For events call \$eventBus->publishWithRouting() with the same arguments. Or publish the batch to a Message Broker with \$messagePublisher->convertAndSend(\$batchMessage).";

    public function test_handler_runs_on_a_coroutine_of_the_sending_process(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = [$payload, Coroutine::getCid(), getmypid()];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);
        $sender = 0;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$sender): void {
            $sender = Coroutine::getCid();
            $ecotone->sendCommandWithRouting('handle', 'payload');
        });

        $this->assertCount(1, $handler->handled);
        $this->assertSame('payload', $handler->handled[0][0]);
        $this->assertNotSame($sender, $handler->handled[0][1]);
        $this->assertSame(getmypid(), $handler->handled[0][2]);
    }

    public function test_handler_on_the_channel_is_recorded_when_framework_tracing_records_the_execution(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), TracingConfiguration::createWithDefaults()->withLevel(TracingLevel::Framework)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload'));

        $this->assertSame(['payload'], $handler->handled);
        $recorded = array_map(trim(...), $ecotone->popExecutionRecording()->lines);
        $this->assertContains('process 1: send command handle', $recorded);
        $this->assertContains('sub-flow process 2: receive async, class@anonymous::handle', $recorded);
        $this->assertContains('handler class@anonymous::handle', $recorded);
        $this->assertContains('↳ taken by: process 2, on a coroutine of the sending process', $recorded);
    }

    #[DataProvider('headers_of_a_dead_letter_replay')]
    public function test_send_outside_a_coroutine_carrying_the_headers_of_a_dead_letter_replay_is_refused(array $headers): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        $refusal = null;
        try {
            $ecotone->sendCommandWithRouting('handle', 'payload', metadata: $headers);
        } catch (ConfigurationException $exception) {
            $refusal = $exception->getMessage();
        }

        $this->assertStringStartsWith('Coroutine message channel `async` cannot send outside a Swoole or OpenSwoole coroutine.', (string) $refusal);
        $this->assertSame([], $handler->handled);
    }

    #[DataProvider('headers_of_a_dead_letter_replay')]
    public function test_send_inside_a_coroutine_carrying_the_headers_of_a_dead_letter_replay_is_handled_on_another_coroutine_like_any_send(array $headers): void
    {
        $handler = new class () {
            public array $handledOn = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handledOn[] = Coroutine::getCid();
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);
        $sender = 0;
        $handledWhenTheSendReturned = [];

        CoroutineTesting::runAtOnce(static function () use ($ecotone, $handler, $headers, &$sender, &$handledWhenTheSendReturned): void {
            $sender = Coroutine::getCid();
            $ecotone->sendCommandWithRouting('handle', 'payload', metadata: $headers);
            $handledWhenTheSendReturned = $handler->handledOn;
        });

        $this->assertSame([], $handledWhenTheSendReturned);
        $this->assertCount(1, $handler->handledOn);
        $this->assertNotSame($sender, $handler->handledOn[0]);
    }

    public static function headers_of_a_dead_letter_replay(): array
    {
        return [
            'the replay header' => [[ErrorContext::DLQ_MESSAGE_REPLIED => '1']],
            'the replay header and the channel as entrypoint' => [[ErrorContext::DLQ_MESSAGE_REPLIED => '1', 'ecotone.messaging.entrypoint' => 'async']],
        ];
    }

    public function test_a_failed_sender_starts_no_handler(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[CommandHandler('send')]
            public function send(string $payload, #[Reference] CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('handle', $payload);
                throw new RuntimeException('sender failed');
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        $failure = null;
        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$failure): void {
            try {
                $ecotone->sendCommandWithRouting('send', 'payload');
            } catch (RuntimeException $exception) {
                $failure = $exception->getMessage();
            }
        });

        $this->assertSame('sender failed', $failure);
        $this->assertSame([], $handler->handled);
    }

    #[DataProvider('concurrency_limits')]
    public function test_concurrency_is_limited_and_waiting_messages_start_in_order(int $limit, int $messages): void
    {
        $handler = new class ($messages) {
            public int $active = 0;
            public int $maximum = 0;
            public array $started = [];
            public array $finished = [];
            public Coroutine\Channel $startedSignals;
            public Coroutine\Channel $release;
            public Coroutine\Channel $finishedSignals;

            public function __construct(int $messages)
            {
                $this->startedSignals = new Coroutine\Channel($messages);
                $this->release = new Coroutine\Channel($messages);
                $this->finishedSignals = new Coroutine\Channel($messages);
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(int $payload): void
            {
                $this->started[] = $payload;
                $this->active++;
                $this->maximum = max($this->maximum, $this->active);
                $this->startedSignals->push(true);
                $this->release->pop();
                $this->active--;
                $this->finished[] = $payload;
                $this->finishedSignals->push(true);
            }
        };
        $default = CoroutineMessageChannelBuilder::create('async');
        $default->withCoroutines(1);
        $limited = $limit === CoroutineMessageChannelBuilder::DEFAULT_COROUTINES ? $default : $default->withCoroutines($limit);
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [$limited], licenceKey: LicenceTesting::VALID_LICENCE);
        $saturation = [];

        CoroutineTesting::runAtOnce(static function () use ($ecotone, $handler, $limit, $messages, &$saturation): void {
            foreach (range(1, $limit) as $number) {
                $ecotone->sendCommandWithRouting('handle', $number);
            }
            foreach (range(1, $limit) as $number) {
                $handler->startedSignals->pop();
            }
            foreach (range($limit + 1, $messages) as $number) {
                $ecotone->sendCommandWithRouting('handle', $number);
            }
            $nextTick = new Coroutine\Channel();
            Event::defer(static fn () => $nextTick->push(true));
            $nextTick->pop();
            $saturation = [$handler->active, $handler->started];
            foreach (range(1, $messages) as $number) {
                $handler->release->push(true);
                $handler->finishedSignals->pop();
            }
        });

        $this->assertSame([$limit, range(1, $limit)], $saturation);
        $this->assertSame($limit, $handler->maximum);
        $this->assertSame(range(1, $messages), $handler->started);
        $this->assertCount($messages, $handler->finished);
    }

    public function test_failed_messages_are_logged_with_the_names_of_their_headers_and_lost_while_others_continue(): void
    {
        $logger = new class () extends AbstractLogger {
            public array $errors = [];
            public array $messages = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if (isset($context['endpoint_id'])) {
                    $this->errors[] = $context;
                    $this->messages[] = (string) $message;
                }
            }
        };
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                if ($payload === 'private-failed-payload') {
                    throw new RuntimeException('handling failed');
                }
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler, 'logger' => $logger], extensionObjects: [ServiceConfiguration::createWithDefaults()->withHeadersInLogContext(['region']), CoroutineMessageChannelBuilder::create('async')->withCoroutines(1), InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static function () use ($ecotone): void {
            $ecotone->sendCommandWithRouting('handle', 'private-failed-payload', metadata: [MessageHeaders::MESSAGE_ID => 'failed-id', MessageHeaders::MESSAGE_CORRELATION_ID => 'failed-correlation', 'token' => 'secret-token', 'region' => 'eu']);
            $ecotone->sendCommandWithRouting('handle', 'accepted');
        });

        $this->assertContains("Coroutine message channel `async` lost a message after endpoint `handle.endpoint` failed. Configure #[Asynchronous('async', asynchronousExecution: [new ErrorChannel('failures')])] or PollingMetadata::create('async')->withErrorChannelName('failures') for this channel, or ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures') for the application, to route failed messages to an error channel; connect that error channel to a durable queue or dead letter to keep them.", $logger->messages);
        $this->assertSame(['accepted'], $handler->handled);
        $this->assertCount(2, $logger->errors);
        $this->assertStringNotContainsString('private-failed-payload', implode("\n", $logger->messages));
        foreach ($logger->errors as $context) {
            $this->assertArrayNotHasKey('payload', $context);
            $this->assertArrayNotHasKey('headers', $context);
            $this->assertStringNotContainsString('secret-token', json_encode($context));
            $this->assertStringNotContainsString('private-failed-payload', json_encode($context));
        }
        $losses = array_values(array_filter($logger->errors, static fn (array $context): bool => isset($context['header_names'])));
        $this->assertCount(1, $losses);
        $context = $losses[0];
        $this->assertSame(['failed-id', 'failed-correlation', 'eu', 'async', 'handle.endpoint', 'handling failed'], [$context['message_id'], $context['correlation_id'], $context['region'], $context['channel'], $context['endpoint_id'], $context['exception']->getMessage()]);
        $this->assertContains('token', $context['header_names']);
    }

    public function test_message_a_handler_rejects_is_logged_as_lost_at_error_level_and_not_handled_again(): void
    {
        $logger = new class () extends AbstractLogger {
            public array $logged = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                $this->logged[] = [(string) $level, (string) $message];
            }
        };
        $handler = new class () {
            public array $received = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->received[] = $payload;
                if ($payload === 'rejected') {
                    throw new RejectMessageException('not for this handler');
                }
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler, 'logger' => $logger], extensionObjects: [CoroutineMessageChannelBuilder::create('async')->withCoroutines(1), InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static function () use ($ecotone): void {
            $ecotone->sendCommandWithRouting('handle', 'rejected');
            $ecotone->sendCommandWithRouting('handle', 'accepted');
        });

        $this->assertSame(['rejected', 'accepted'], $handler->received);
        $this->assertSame(
            [['error', 'Coroutine message channel `async` lost a message after endpoint `handle.endpoint` failed.']],
            array_values(array_map(
                static fn (array $logged): array => [$logged[0], substr(string: $logged[1], offset: 0, length: 89)],
                array_filter($logger->logged, static fn (array $logged): bool => str_contains($logged[1], 'lost a message')),
            )),
        );
    }

    public function test_sending_outside_a_coroutine_is_refused(): void
    {
        $ecotone = $this->bootstrap_channel();
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Coroutine message channel `async` cannot send outside a Swoole or OpenSwoole coroutine. This can happen in a console command, a consumer started without --coroutines, or an HTTP server with enable_coroutine disabled. For HTTP requests set enable_coroutine=true on the server; for a sending consumer run ecotone:run <source-channel> --coroutines=N; for a console command run the command inside a Swoole or OpenSwoole coroutine. In tests, limit the #[ServiceContext] method returning CoroutineMessageChannelBuilder to the environments that run on Swoole or OpenSwoole, for example #[Environment([\'prod\', \'dev\'])], register SimpleMessageChannelBuilder::createQueueChannel(\'async\') in the test environment and call the flow test support\'s run(\'async\'). An uncaught send failure rolls back the sender\'s Ecotone transaction.');

        $ecotone->sendCommandWithRouting('handle', 'payload');
    }

    public function test_polling_concurrency_is_refused_at_bootstrap(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Coroutine message channel `async` has no separate polling consumer to configure: it is consumed in the process that sent the message. Remove PollingMetadata::withCoroutines() for `async` and set concurrency with CoroutineMessageChannelBuilder::withCoroutines() instead.');

        $this->bootstrap_channel([PollingMetadata::create('async')->withCoroutines(2)]);
    }

    public function test_starting_a_consumer_is_refused(): void
    {
        $ecotone = $this->bootstrap_channel();
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Coroutine message channel `async` is consumed in the process that sent the message, so ecotone:run and ConfiguredMessagingSystem::run() cannot start a separate consumer for it. Send commands or publish events to handlers marked #[Asynchronous(\'async\')]; they start automatically in the sending process. Set concurrency with CoroutineMessageChannelBuilder::withCoroutines(), or register a queue channel under `async` to consume it with ecotone:run.');

        $ecotone->run('async', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
    }

    public function test_delayed_message_waits_on_a_coroutine_timer(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Delayed(milliseconds: 500)]
            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->handled[] = [$payload, $clock->now()->format('Y-m-d H:i:s.u')];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE, initialTime: new DateTimeImmutable('2026-03-01 12:00:00'));
        $waitsBeforeHandling = [];
        $ecotone->whenWaiting(static function (DateTimeImmutable $now) use ($ecotone, $handler, &$waitsBeforeHandling): void {
            if ($handler->handled === []) {
                $waitsBeforeHandling[] = $now->format('Y-m-d H:i:s.u');
                $ecotone->changeTimeTo($now);
            }
        });

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload'));

        $this->assertSame(['2026-03-01 12:00:00.500000'], $waitsBeforeHandling);
        $this->assertSame([['payload', '2026-03-01 12:00:00.500000']], $handler->handled);
    }

    public function test_delayed_retry_returns_to_the_coroutine_channel_after_its_delay(): void
    {
        $handler = new class () {
            public int $attempts = 0;
            public array $handled = [];

            #[Asynchronous('async', asynchronousExecution: [new DelayedRetry(initialDelayInMilliseconds: 500, maxRetries: 1)])]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->attempts++;
                if ($this->attempts === 1) {
                    throw new RuntimeException('try later');
                }
                $this->handled[] = [$payload, $clock->now()->format('Y-m-d H:i:s.u')];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)], licenceKey: LicenceTesting::VALID_LICENCE, initialTime: new DateTimeImmutable('2026-03-01 12:00:00'));
        $ecotone->whenWaiting(static function (DateTimeImmutable $now) use ($ecotone): void {
            $ecotone->changeTimeTo($now);
        });

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload'));

        $this->assertSame(2, $handler->attempts);
        $this->assertSame([['payload', '2026-03-01 12:00:00.500000']], $handler->handled);
    }

    public function test_command_bus_returns_before_even_a_non_yielding_handler_finishes(): void
    {
        $handler = new class () {
            public array $steps = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->steps[] = 'handled';
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static function () use ($ecotone, $handler): void {
            $ecotone->sendCommandWithRouting('handle', 'payload');
            $handler->steps[] = 'returned';
        });

        $this->assertSame(['returned', 'handled'], $handler->steps);
    }

    public function test_class_routed_objects_keep_their_identity_with_service_context_registration(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[ServiceContext]
            public function channel(): CoroutineMessageChannelBuilder
            {
                return CoroutineMessageChannelBuilder::create('async');
            }

            #[Asynchronous('async')]
            #[CommandHandler(endpointId: 'handle.endpoint')]
            public function handle(CoroutineChannelCommand $command): void
            {
                $this->handled[] = $command;
            }
        };
        $command = new CoroutineChannelCommand(static fn () => 'not serializable');
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommand($command));

        $this->assertSame([$command], $handler->handled);
    }

    public function test_failed_gateway_discards_messages_and_successful_gateway_releases_them(): void
    {
        $handler = new class () {
            public bool $fail = true;
            public array $handled = [];

            #[InternalHandler('gateway.input')]
            public function dispatch(string $payload, #[Reference] CommandBus $bus): void
            {
                $bus->sendWithRouting('handle', $payload);
                if ($this->fail) {
                    throw new RuntimeException('gateway failed');
                }
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([CoroutineChannelGateway::class], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, $handler, &$failure): void {
            try {
                $ecotone->getGateway(CoroutineChannelGateway::class)->dispatch('discarded');
            } catch (RuntimeException $exception) {
                $failure = $exception->getMessage();
            }
            $handler->fail = false;
            $ecotone->getGateway(CoroutineChannelGateway::class)->dispatch('released');
        });

        $this->assertSame('gateway failed', $failure);
        $this->assertSame(['released'], $handler->handled);
    }

    public function test_instant_retry_runs_in_the_ordinary_asynchronous_consumer(): void
    {
        $handler = new class () {
            public int $attempts = 0;
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->attempts++;
                if ($this->attempts === 1) {
                    throw new RuntimeException('retry now');
                }
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(true, 1)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload'));

        $this->assertSame(2, $handler->attempts);
        $this->assertSame(['payload'], $handler->handled);
    }

    public function test_handler_scoped_error_channel_receives_the_failure_and_headers(): void
    {
        $handler = new class () {
            public array $failures = [];

            #[Asynchronous('async', asynchronousExecution: [new ErrorChannel('failures')])]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                throw new RuntimeException('handling failed');
            }

            #[InternalHandler('failures')]
            public function failed(string $payload, #[Header(ErrorContext::EXCEPTION_MESSAGE)] string $exception, #[Header('tenant')] string $tenant): void
            {
                $this->failures[] = [$payload, $exception, $tenant];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload', metadata: ['tenant' => 'failed-tenant']));

        $this->assertSame([['payload', 'handling failed', 'failed-tenant']], $handler->failures);
    }

    public function test_polling_metadata_error_channel_receives_the_failure_and_headers(): void
    {
        $handler = new class () {
            public array $failures = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                throw new RuntimeException('handling failed');
            }

            #[InternalHandler('failures')]
            public function failed(string $payload, #[Header(ErrorContext::EXCEPTION_MESSAGE)] string $exception, #[Header('tenant')] string $tenant): void
            {
                $this->failures[] = [$payload, $exception, $tenant];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), PollingMetadata::create('async')->withErrorChannelName('failures'), InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload', metadata: ['tenant' => 'failed-tenant']));

        $this->assertSame([['payload', 'handling failed', 'failed-tenant']], $handler->failures);
    }

    #[DataProvider('headers_the_channel_refuses')]
    public function test_a_message_the_channel_refuses_for_its_header_reaches_the_error_channel_of_the_bus_with_that_refusal(string $header, mixed $value): void
    {
        $handler = new class () {
            public array $failures = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
            }

            #[InternalHandler('failures')]
            public function failed(string $payload, #[Header(ErrorContext::EXCEPTION_MESSAGE)] string $exception, #[Header(ErrorContext::EXCEPTION_CODE)] int $code, #[Header('tenant')] string $tenant): void
            {
                $this->failures[] = [$payload, strtok($exception, '.'), $code, $tenant];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([CoroutineChannelCommandBusWithErrorChannel::class], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->getGateway(CoroutineChannelCommandBusWithErrorChannel::class)->sendWithRouting('handle', 'payload', metadata: [$header => $value, 'tenant' => 'acme']));

        $given = is_string($value) ? 'text that is not a number' : 'a value of type ' . $value::class;
        $this->assertSame([['payload', "Coroutine message channel `async` cannot take a message whose `{$header}` header is {$given}", MessagingErrorCode::HeaderValueOfWrongType->value, 'acme']], $handler->failures);
    }

    public static function headers_the_channel_refuses(): iterable
    {
        yield 'delay' => [MessageHeaders::DELIVERY_DELAY, 'tomorrow'];
        yield 'priority' => [MessageHeaders::PRIORITY, Duration::seconds(1)];
    }

    public function test_console_consumer_start_is_refused(): void
    {
        $ecotone = $this->bootstrap_channel();
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Coroutine message channel `async` is consumed in the process that sent the message, so ecotone:run and ConfiguredMessagingSystem::run() cannot start a separate consumer for it. Send commands or publish events to handlers marked #[Asynchronous(\'async\')]; they start automatically in the sending process. Set concurrency with CoroutineMessageChannelBuilder::withCoroutines(), or register a queue channel under `async` to consume it with ecotone:run.');

        $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'async', 'finishWhenNoMessages' => true, 'coroutines' => 2]);
    }

    #[DataProvider('delivery_delays')]
    public function test_delay_header_accepts_durations_and_an_absolute_time(mixed $delay): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->handled[] = $clock->now()->format('Y-m-d H:i:s.u');
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE, initialTime: new DateTimeImmutable('2026-03-01 12:00:00'));
        $ecotone->whenWaiting(static function (DateTimeImmutable $now) use ($ecotone): void {
            $ecotone->changeTimeTo($now);
        });

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload', metadata: [MessageHeaders::DELIVERY_DELAY => $delay]));

        $this->assertSame(['2026-03-01 12:00:00.500000'], $handler->handled);
    }

    public static function delivery_delays(): array
    {
        return [[500], [Duration::milliseconds(500)], [new DateTimeImmutable('2026-03-01 12:00:00.500000')]];
    }

    #[DataProvider('unreadable_delays')]
    public function test_a_message_with_an_unreadable_delay_fails_its_command_before_any_message_is_sent(mixed $delay, string $given): void
    {
        $handler = self::handler_sending_three_messages();
        $ecotone = self::bootstrap_with_pinned_time($handler);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, $delay, &$failure): void {
            try {
                $ecotone->sendCommandWithRouting(routingKey: 'send', command: 'broken', metadata: ['delays' => [null, $delay, null]]);
            } catch (Throwable $exception) {
                $failure = $exception;
            }
            $ecotone->sendCommandWithRouting('send', 'next');
        });

        $this->assertSame(MessagingErrorCode::HeaderValueOfWrongType->value, $failure?->getCode());
        $this->assertSame("Coroutine message channel `async` cannot take a message whose `deliveryDelay` header is {$given}. Accepted are a number of milliseconds (500, 500.0 or '500'), a boolean (true is 1 millisecond), an Ecotone\\Api\\Scheduling\\Duration such as Duration::milliseconds(500), and a DateTimeInterface with the moment to handle the message at, up to about 292000 years after 1970. Leave the header out for no delay.", $failure->getMessage());
        $this->assertSame(['next 0', 'next 1', 'next 2'], array_column($handler->handled, 0));
    }

    public static function unreadable_delays(): array
    {
        return [
            'text' => ['abc', 'text that is not a number'],
            'text starting with a number' => ['12abc', 'text that is not a number'],
            'empty text' => ['', 'text that is not a number'],
            'text starting with a minus' => ['-abc', 'text that is not a number'],
            'hexadecimal text' => ['0x1F', 'text that is not a number'],
            'a date as text' => ['2026-03-01T12:00:01Z', 'text that is not a number'],
            'text of a number that is infinite as a float' => ['1e400', 'the text of a number that is not finite'],
            'text of a negative number that is infinite as a float' => ['-1e400', 'the text of a number that is not finite'],
            'text of a number that is too large' => ['1e20', 'the text of a number that is too large'],
            'empty array' => [[], 'a value of type array'],
            'array' => [[500], 'a value of type array'],
            'object' => [new DateInterval('PT1S'), 'a value of type DateInterval'],
            'not a number' => [NAN, 'a number that is not finite'],
            'infinite' => [INF, 'a number that is not finite'],
            'negative infinite' => [-INF, 'a number that is not finite'],
            'float outside of 64 bits' => [1e20, 'a number that is too large'],
            'integer that is too large in microseconds' => [PHP_INT_MAX, 'a number that is too large'],
            'integer that is too large for the clock' => [9_222_500_000_000_000, 'a number that is too large'],
            'duration that is too large' => [Duration::microseconds(PHP_INT_MAX), 'a Duration that is too large'],
            'date that is too far in the future' => [self::first_of_january(300_000), 'a date that is too far in the future'],
            'date whose timestamp does not fit 64 bits' => [self::first_of_january(10 ** 12), 'a date that is too far in the future'],
        ];
    }

    private static function first_of_january(int $year): DateTimeImmutable
    {
        return (new DateTimeImmutable('2026-03-01 12:00:00'))->setDate(year: $year, month: 1, day: 1);
    }

    #[DataProvider('unreadable_priorities')]
    public function test_a_message_with_an_unreadable_priority_fails_its_command_before_any_message_is_sent(mixed $priority, string $given): void
    {
        $handler = self::handler_sending_three_messages();
        $ecotone = self::bootstrap_with_pinned_time($handler);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, $priority, &$failure): void {
            try {
                $ecotone->sendCommandWithRouting(routingKey: 'send', command: 'broken', metadata: ['priorities' => [1, $priority, 1]]);
            } catch (Throwable $exception) {
                $failure = $exception;
            }
            $ecotone->sendCommandWithRouting('send', 'next');
        });

        $this->assertSame(MessagingErrorCode::HeaderValueOfWrongType->value, $failure?->getCode());
        $this->assertSame("Coroutine message channel `async` cannot take a message whose `priority` header is {$given}. Accepted are a number such as 5, of which the whole part counts, and text, a boolean or an array, which PHP casts to a whole number; the waiting message with the highest one is handled first. Leave the header out for the default priority of 1.", $failure->getMessage());
        $this->assertSame(['next 0', 'next 1', 'next 2'], array_column($handler->handled, 0));
    }

    public static function unreadable_priorities(): array
    {
        return [
            'duration' => [Duration::seconds(1), 'a value of type Ecotone\\Api\\Scheduling\\Duration'],
            'object' => [new DateInterval('PT1S'), 'a value of type DateInterval'],
            'not a number' => [NAN, 'a number that is not finite'],
            'infinite' => [INF, 'a number that is not finite'],
            'float outside of 64 bits' => [1e20, 'a number that is too large'],
        ];
    }

    #[DataProvider('priorities_cast_to_whole_numbers')]
    public function test_priorities_order_the_waiting_messages_as_whole_numbers(array $priorities): void
    {
        $handler = self::handler_sending_three_messages();
        $ecotone = self::bootstrap_with_pinned_time($handler);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting(routingKey: 'send', command: 'order', metadata: ['priorities' => $priorities]));

        $this->assertSame(['order 1', 'order 2', 'order 0'], array_column($handler->handled, 0));
    }

    public static function priorities_cast_to_whole_numbers(): array
    {
        return [
            'text and an array' => [['abc', '7', [5]]],
            'booleans' => [[false, 2, true]],
            'fractions' => [[1, 2.1, 2.9]],
        ];
    }

    public function test_a_batch_message_fails_its_command_before_any_message_is_sent_and_its_entries_sent_one_by_one_are_handled(): void
    {
        $handler = new class () {
            public int $attempts = 0;
            public array $handled = [];

            #[CommandHandler('send.batch')]
            public function send_batch(BatchMessage $batchMessage, #[Reference] CommandBus $commandBus): void
            {
                $this->attempts++;
                $commandBus->sendWithRouting('handle', 'first');
                $commandBus->sendWithRouting('handle', $batchMessage);
            }

            #[CommandHandler('send.entries')]
            public function send_entries(BatchMessage $batchMessage, #[Reference] CommandBus $commandBus): void
            {
                foreach ($batchMessage->entries as $entry) {
                    $commandBus->sendWithRouting('handle', $entry['payload'], metadata: $entry['headers']);
                }
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload, #[Header('tenant')] ?string $tenant = null): void
            {
                $this->handled[] = [$payload, $tenant];
            }
        };
        $ecotone = self::bootstrap_with_pinned_time($handler, [InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3)]);
        $batchMessage = BatchMessage::constructEmpty()->append('second', ['tenant' => 'a'])->append('third', ['tenant' => 'b']);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, $batchMessage, &$failure): void {
            $failure = self::failure_of(static fn () => $ecotone->sendCommandWithRouting('send.batch', $batchMessage));
            $ecotone->sendCommandWithRouting('send.entries', $batchMessage);
        });

        $this->assertSame(MessagingErrorCode::CoroutineChannelTakesNoBatchMessage->value, $failure?->getCode());
        $this->assertSame(self::BATCH_REFUSED, $failure->getMessage());
        $this->assertSame(1, $handler->attempts);
        $this->assertSame([['second', 'a'], ['third', 'b']], $handler->handled);
    }

    #[DataProvider('readable_delays')]
    public function test_a_readable_delay_is_resolved_to_its_milliseconds(mixed $delay, string $handledAt): void
    {
        $handler = self::handler_sending_three_messages();
        $ecotone = self::bootstrap_with_pinned_time($handler);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting(routingKey: 'send', command: 'accepted', metadata: ['delays' => [null, $delay, null]]));

        $handled = array_column(array: $handler->handled, column_key: 1, index_key: 0);
        ksort($handled);
        $this->assertSame(['accepted 0' => '12:00:00.000000', 'accepted 1' => $handledAt, 'accepted 2' => '12:00:00.000000'], $handled);
    }

    public static function readable_delays(): array
    {
        return [
            'text of a number' => ['500', '12:00:00.500000'],
            'text of a decimal number' => ['1000.0', '12:00:01.000000'],
            'text of a number with an exponent' => ['1e3', '12:00:01.000000'],
            'text of a number between spaces' => [' 500 ', '12:00:00.500000'],
            'text of a fraction' => ['0.5', '12:00:00.000500'],
            'float' => [500.0, '12:00:00.500000'],
            'fraction' => [500.7, '12:00:00.500700'],
            'mutable date' => [new DateTime('2026-03-01 12:00:00.500000'), '12:00:00.500000'],
            'true' => [true, '12:00:00.001000'],
            'false' => [false, '12:00:00.000000'],
            'null' => [null, '12:00:00.000000'],
            'zero' => [0, '12:00:00.000000'],
            'text of zero' => ['0', '12:00:00.000000'],
            'negative number' => [-5, '12:00:00.000000'],
            'negative number too large in microseconds' => [-(10 ** 18), '12:00:00.000000'],
            'negative fraction' => [-1.5, '12:00:00.000000'],
            'text of a negative number' => ['-5', '12:00:00.000000'],
            'negative duration' => [Duration::milliseconds(-5), '12:00:00.000000'],
            'negative float outside of 64 bits' => [-1e19, '12:00:00.000000'],
            'text of a negative number outside of 64 bits' => ['-1e19', '12:00:00.000000'],
            'negative duration that is as long as possible' => [Duration::microseconds(PHP_INT_MIN), '12:00:00.000000'],
            'date in the past' => [new DateTimeImmutable('2026-03-01 11:00:00'), '12:00:00.000000'],
            'date before the range of the clock' => [self::first_of_january(-300_000), '12:00:00.000000'],
            'date in the past whose timestamp does not fit 64 bits' => [self::first_of_january(-(10 ** 12)), '12:00:00.000000'],
            'date with another time zone' => [new DateTimeImmutable('2026-03-02 02:00:00.500000+14:00'), '12:00:00.500000'],
        ];
    }

    public function test_an_unreadable_delay_sent_outside_a_command_is_refused_with_the_same_exception_at_once(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[EventHandler('happened', endpointId: 'happened.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = self::bootstrap_with_pinned_time($handler);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$failure): void {
            $ecotone->publishEventWithRouting('happened', 'before');
            try {
                $ecotone->publishEventWithRouting(routingKey: 'happened', event: 'broken', metadata: [MessageHeaders::DELIVERY_DELAY => 'abc']);
            } catch (Throwable $exception) {
                $failure = $exception;
            }
            $ecotone->publishEventWithRouting('happened', 'after');
        });

        $this->assertSame(MessagingErrorCode::HeaderValueOfWrongType->value, $failure?->getCode());
        $this->assertStringStartsWith('Coroutine message channel `async` cannot take a message whose `deliveryDelay` header is text that is not a number.', $failure->getMessage());
        $this->assertSame(['before', 'after'], $handler->handled);
    }

    public function test_a_batch_message_sent_outside_a_command_is_refused_with_the_same_exception_at_once(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[EventHandler('happened', endpointId: 'happened.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = self::bootstrap_with_pinned_time($handler);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$failure): void {
            try {
                $ecotone->publishEventWithRouting('happened', BatchMessage::constructEmpty()->append('entry'));
            } catch (Throwable $exception) {
                $failure = $exception;
            }
            $ecotone->publishEventWithRouting('happened', 'after');
        });

        $this->assertSame(MessagingErrorCode::CoroutineChannelTakesNoBatchMessage->value, $failure?->getCode());
        $this->assertSame(self::BATCH_REFUSED, $failure->getMessage());
        $this->assertSame(['after'], $handler->handled);
    }

    public function test_an_unreadable_delay_a_channel_interceptor_sets_before_the_holding_fails_the_command_before_any_message_is_sent(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[CommandHandler('send')]
            public function send(array $delays, #[Reference] CommandBus $commandBus): void
            {
                foreach ($delays as $delay) {
                    $commandBus->sendWithRouting('handle', "delay {$delay}", metadata: ['requestedDelay' => $delay]);
                }
            }

            #[ChannelInterceptor('async', changeHeaders: true, precedence: 2010)]
            public function delay(#[Header('requestedDelay')] string $requestedDelay): array
            {
                return [MessageHeaders::DELIVERY_DELAY => $requestedDelay];
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->handled[] = [$payload, $clock->now()->format('H:i:s.u')];
            }
        };
        $ecotone = self::bootstrap_with_pinned_time($handler);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$failure): void {
            $failure = self::failure_of(static fn () => $ecotone->sendCommandWithRouting('send', ['100', 'abc']));
            $ecotone->sendCommandWithRouting('send', ['500']);
        });

        $this->assertSame(MessagingErrorCode::HeaderValueOfWrongType->value, $failure?->getCode());
        $this->assertSame([['delay 500', '12:00:00.500000']], $handler->handled);
    }

    public function test_an_unreadable_delay_a_channel_interceptor_sets_after_the_commit_is_logged_with_the_same_exception_and_the_sender_succeeds(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[ChannelInterceptor('async', changeHeaders: true)]
            public function delay(string $payload): array
            {
                return [MessageHeaders::DELIVERY_DELAY => 'abc'];
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $logger = new class () extends AbstractLogger {
            public array $lost = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if (str_contains((string) $message, 'lost a message')) {
                    $this->lost[] = $context['exception_code'];
                }
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler, 'logger' => $logger], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload'));

        $this->assertSame([MessagingErrorCode::HeaderValueOfWrongType->value], $logger->lost);
        $this->assertSame([], $handler->handled);
    }

    private static function failure_of(Closure $send): ?Throwable
    {
        try {
            $send();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    private static function handler_sending_three_messages(): object
    {
        return new class () {
            public array $handled = [];

            #[CommandHandler('send')]
            public function send(string $payload, #[Reference] CommandBus $bus, #[Header('delays')] array $delays = [], #[Header('priorities')] array $priorities = []): void
            {
                foreach ([0, 1, 2] as $number) {
                    $bus->sendWithRouting(routingKey: 'handle', command: "{$payload} {$number}", metadata: [
                        MessageHeaders::DELIVERY_DELAY => $delays[$number] ?? null,
                        MessageHeaders::PRIORITY => $priorities[$number] ?? null,
                    ]);
                }
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload, #[Reference] EcotoneClockInterface $clock): void
            {
                $this->handled[] = [$payload, $clock->now()->format('H:i:s.u')];
            }
        };
    }

    private static function bootstrap_with_pinned_time(object $handler, array $extensionObjects = []): FlowTestSupport
    {
        $ecotone = EcotoneLite::bootstrapFlowTesting(classesToResolve: [], containerOrAvailableServices: [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), ...$extensionObjects], licenceKey: LicenceTesting::VALID_LICENCE, initialTime: new DateTimeImmutable('2026-03-01 12:00:00'));
        $ecotone->whenWaiting(static function (DateTimeImmutable $now) use ($ecotone): void {
            $ecotone->changeTimeTo($now);
        });

        return $ecotone;
    }

    public function test_a_retried_sender_discards_messages_from_its_failed_attempt(): void
    {
        $handler = new class () {
            public int $attempts = 0;
            public array $handled = [];

            #[CommandHandler('send')]
            public function send(string $payload, #[Reference] CommandBus $bus): void
            {
                $this->attempts++;
                $bus->sendWithRouting('handle', $this->attempts);
                if ($this->attempts === 1) {
                    throw new RuntimeException('sender failed');
                }
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(int $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 1)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('send', 'payload'));

        $this->assertSame(2, $handler->attempts);
        $this->assertSame([2], $handler->handled);
    }

    public function test_retried_outer_command_discards_messages_from_its_failed_nested_call(): void
    {
        $handler = new class () {
            public int $attempts = 0;
            public int $outerAttempts = 0;
            public array $handled = [];

            #[CommandHandler('outer')]
            public function outer(string $payload, #[Reference] CommandBus $bus): void
            {
                $this->outerAttempts++;
                $bus->sendWithRouting('handle', 0);
                $bus->sendWithRouting('inner', $payload);
            }

            #[CommandHandler('inner')]
            public function inner(string $payload, #[Reference] CommandBus $bus): void
            {
                $this->attempts++;
                $bus->sendWithRouting('handle', $this->attempts);
                if ($this->attempts === 1) {
                    throw new RuntimeException('inner sender failed');
                }
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(int $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 1)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('outer', 'payload'));

        $this->assertSame(2, $handler->outerAttempts);
        $this->assertSame(2, $handler->attempts);
        $this->assertSame([0, 2], $handler->handled);
    }

    public function test_failed_console_command_starts_no_handler(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[ConsoleCommand('send-and-fail')]
            public function send(#[Reference] CommandBus $bus): void
            {
                $bus->sendWithRouting('handle', 'from-console');
                throw new RuntimeException('console failed');
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$failure): void {
            try {
                $ecotone->runConsoleCommand('send-and-fail', []);
            } catch (RuntimeException $exception) {
                $failure = $exception->getMessage();
            }
        });

        $this->assertSame('console failed', $failure);
        $this->assertSame([], $handler->handled);
    }

    public function test_console_command_holds_messages_until_it_returns(): void
    {
        $handler = new class () {
            public array $handled = [];
            public array $handledBeforeReturn = [];

            #[ConsoleCommand('send.coroutine')]
            public function send(#[Reference] CommandBus $bus): void
            {
                $bus->sendWithRouting('handle', 'payload');
                $nextTick = new Coroutine\Channel();
                Event::defer(static fn () => $nextTick->push(true));
                $nextTick->pop();
                $this->handledBeforeReturn = $this->handled;
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'console.held.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $flow = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $flow->runConsoleCommand('send.coroutine'));

        $this->assertSame([], $handler->handledBeforeReturn);
        $this->assertSame(['payload'], $handler->handled);
    }

    public function test_delayed_message_due_in_less_than_a_millisecond_is_handled_without_a_warning(): void
    {
        $clock = new class () implements ClockInterface {
            private int $microseconds = 0;

            public function now(): DateTimeImmutable
            {
                return (new DateTimeImmutable('2026-03-01 12:00:00'))->modify('+' . ++$this->microseconds . ' microseconds');
            }
        };
        $handler = new class () {
            public array $handled = [];

            #[Delayed(milliseconds: 1)]
            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler, ClockInterface::class => $clock], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);
        $warnings = [];
        set_error_handler(static function (int $level, string $warning) use (&$warnings): bool {
            $warnings[] = $warning;

            return true;
        });

        try {
            CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload'));
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
        $this->assertSame(['payload'], $handler->handled);
    }

    public function test_delayed_message_with_hooks_off_does_not_stall_a_sibling_coroutine(): void
    {
        $clock = new class () implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('now');
            }
        };
        $handler = new class () {
            public array $handled = [];

            #[Delayed(milliseconds: 400)]
            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }

            #[Asynchronous('async')]
            #[CommandHandler('sibling', endpointId: 'sibling.endpoint')]
            public function sibling(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler, ClockInterface::class => $clock], extensionObjects: [CoroutineMessageChannelBuilder::create('async')->withCoroutines(1)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnceWithHooks(
            0,
            static function () use ($ecotone): void {
                $ecotone->sendCommandWithRouting('handle', 'payload');
            },
            static function () use ($ecotone): void {
                (new Coroutine\Channel())->pop(0.001);
                $ecotone->sendCommandWithRouting('sibling', 'sibling');
            },
        );

        $this->assertSame(['sibling', 'payload'], $handler->handled);
    }

    public function test_delays_wait_on_the_coroutine_timer_beside_a_sleep_service_of_the_application(): void
    {
        $sleep = new class () implements SleepInterface {
            public array $slept = [];

            public function sleep(Duration $duration): void
            {
                $this->slept[] = $duration->inMilliseconds();
            }
        };
        $handler = new class () {
            public array $handled = [];

            #[Delayed(milliseconds: 20)]
            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload, #[Reference] SleepInterface $sleep): void
            {
                $this->handled[] = [$payload, $sleep];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler, SleepInterface::class => $sleep], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload'));

        $this->assertSame([['payload', $sleep]], $handler->handled);
        $this->assertSame([], $sleep->slept);
    }

    public function test_consumer_stop_handlers_are_not_called_when_the_channel_is_drained(): void
    {
        $handler = new class () {
            public array $handled = [];
            public int $stops = 0;

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }

            #[OnConsumerStop]
            public function count_stop(): void
            {
                $this->stops++;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')->withCoroutines(2)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static function () use ($ecotone): void {
            $ecotone->sendCommandWithRouting('handle', 'first');
            $ecotone->sendCommandWithRouting('handle', 'second');
            $ecotone->sendCommandWithRouting('handle', 'third');
        });

        $this->assertSame(['first', 'second', 'third'], $handler->handled);
        $this->assertSame(0, $handler->stops);
    }

    public function test_consumer_stop_handlers_are_still_called_for_a_polling_consumer_beside_the_channel(): void
    {
        $handler = new class () {
            public array $stopped = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
            }

            #[Asynchronous('queue')]
            #[CommandHandler('queued', endpointId: 'queued.endpoint')]
            public function queued(string $payload): void
            {
            }

            #[OnConsumerStop]
            public function record_stop(string $endpointId): void
            {
                $this->stopped[] = $endpointId;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), SimpleMessageChannelBuilder::createQueueChannel('queue')], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static function () use ($ecotone): void {
            $ecotone->sendCommandWithRouting('handle', 'payload');
            $ecotone->sendCommandWithRouting('queued', 'payload');
        });
        $ecotone->run('queue', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(['queue'], $handler->stopped);
    }

    public function test_a_failed_asynchronous_sender_starts_no_handler(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('senders')]
            #[CommandHandler('send', endpointId: 'send.endpoint')]
            public function send(string $payload, #[Reference] CommandBus $bus): void
            {
                $bus->sendWithRouting('handle', $payload);
                throw new RuntimeException('sender failed');
            }

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), SimpleMessageChannelBuilder::createQueueChannel('senders'), InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)], licenceKey: LicenceTesting::VALID_LICENCE);
        $ecotone->sendCommandWithRouting('send', 'payload');

        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$failure): void {
            try {
                $ecotone->run('senders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            } catch (RuntimeException $exception) {
                $failure = $exception->getMessage();
            }
        });

        $this->assertSame('sender failed', $failure);
        $this->assertSame([], $handler->handled);
    }

    public function test_an_aggregate_command_handler_runs_on_the_channel(): void
    {
        $aggregate = new #[Aggregate] class () {
            #[Identifier]
            public string $orderId = '';
            public bool $shipped = false;

            #[CommandHandler('order.place')]
            public static function place(string $orderId): self
            {
                $order = new self();
                $order->orderId = $orderId;

                return $order;
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.ship', endpointId: 'order.ship.endpoint')]
            public function ship(): void
            {
                $this->shipped = true;
            }

            #[QueryHandler('order.is_shipped')]
            public function is_shipped(): bool
            {
                return $this->shipped;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([$aggregate::class], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);
        $ecotone->sendCommandWithRouting('order.place', 'order-1');
        $shippedWhenTheSenderReturned = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$shippedWhenTheSenderReturned): void {
            $ecotone->sendCommandWithRouting('order.ship', metadata: ['aggregate.id' => 'order-1']);
            $shippedWhenTheSenderReturned = $ecotone->sendQueryWithRouting('order.is_shipped', metadata: ['aggregate.id' => 'order-1']);
        });

        $this->assertFalse($shippedWhenTheSenderReturned);
        $this->assertTrue($ecotone->sendQueryWithRouting('order.is_shipped', metadata: ['aggregate.id' => 'order-1']));
    }

    public function test_a_saga_event_handler_runs_on_the_channel(): void
    {
        $saga = new #[Saga] class () {
            #[Identifier]
            public string $orderId = '';
            public array $steps = [];

            #[Asynchronous('async')]
            #[EventHandler(endpointId: 'fulfilment.start.endpoint')]
            public static function start(CoroutineChannelOrderWasPlaced $event): self
            {
                $saga = new self();
                $saga->orderId = $event->orderId;
                $saga->steps[] = 'started';

                return $saga;
            }

            #[Asynchronous('async')]
            #[EventHandler(endpointId: 'fulfilment.pay.endpoint')]
            public function pay(CoroutineChannelOrderWasPaid $event): void
            {
                $this->steps[] = 'paid';
            }

            #[QueryHandler('fulfilment.steps')]
            public function steps(): array
            {
                return $this->steps;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([$saga::class], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->publishEvent(new CoroutineChannelOrderWasPlaced('order-1')));
        CoroutineTesting::runAtOnce(static fn () => $ecotone->publishEvent(new CoroutineChannelOrderWasPaid('order-1')));

        $this->assertSame(['started', 'paid'], $ecotone->sendQueryWithRouting('fulfilment.steps', metadata: ['aggregate.id' => 'order-1']));
    }

    #[DataProvider('channel_chains')]
    public function test_a_handler_chaining_the_channel_with_another_channel_is_refused_at_bootstrap(object $handler, string $chain): void
    {
        $this->expectException(ConfigurationException::class);
        $class = $handler::class;
        $this->expectExceptionMessage("Coroutine message channel `async` cannot be chained with other channels in #[Asynchronous([{$chain}])] on handler `{$class}::handle` (endpoint `handle.endpoint`): it hands the message over inside the sending process, without the serialisation and acknowledgement a chain of channels relies on. List only `async` in #[Asynchronous], or use channels consumed with ecotone:run for the whole chain.");

        EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), SimpleMessageChannelBuilder::createQueueChannel('queue')], licenceKey: LicenceTesting::VALID_LICENCE);
    }

    public static function channel_chains(): array
    {
        return [
            [new class () {
                #[Asynchronous(['queue', 'async'])]
                #[CommandHandler('handle', endpointId: 'handle.endpoint')]
                public function handle(string $payload): void
                {
                }
            }, "'queue', 'async'"],
            [new class () {
                #[Asynchronous(['async', 'queue'])]
                #[CommandHandler('handle', endpointId: 'handle.endpoint')]
                public function handle(string $payload): void
                {
                }
            }, "'async', 'queue'"],
        ];
    }

    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function test_a_termination_signal_during_a_handler_reaches_the_handler_the_application_installed(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
                posix_kill(posix_getpid(), SIGTERM);
                $this->handled[] = $payload;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);
        $signalsReceivedByTheApplication = 0;
        $asyncSignalsBefore = pcntl_async_signals(true);
        $handlerBefore = pcntl_signal_get_handler(SIGTERM);
        pcntl_signal(SIGTERM, static function () use (&$signalsReceivedByTheApplication): void {
            $signalsReceivedByTheApplication++;
        });

        try {
            CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload'));
        } finally {
            pcntl_signal(SIGTERM, $handlerBefore);
            pcntl_async_signals($asyncSignalsBefore);
        }

        $this->assertSame(['payload'], $handler->handled);
        $this->assertSame(1, $signalsReceivedByTheApplication);
    }

    public function test_a_handler_can_send_to_its_own_channel_with_one_coroutine(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(int $payload, #[Reference] CommandBus $bus): void
            {
                $this->handled[] = $payload;
                if ($payload < 3) {
                    $bus->sendWithRouting('handle', $payload + 1);
                }
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')->withCoroutines(1)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('handle', 1));

        $this->assertSame([1, 2, 3], $handler->handled);
    }

    #[DataProvider('unsupported_polling_limits')]
    public function test_polling_consumer_limits_are_refused_at_bootstrap(PollingMetadata $metadata, string $setting, string $reason): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("Coroutine message channel `async` cannot use PollingMetadata::{$setting}(): {$reason} Remove this setting, or use a channel consumed with ecotone:run.");

        $this->bootstrap_channel([$metadata]);
    }

    public static function unsupported_polling_limits(): array
    {
        $reason = 'it is consumed inside the sending process, so there is no separate consumer process to stop.';
        $schedule = 'it starts each message as soon as its sender succeeds, so there is no polling schedule to set.';
        return [
            [PollingMetadata::create('async')->withTestingSetup(), 'withStopOnError', $reason],
            [PollingMetadata::create('async')->withFinishWhenNoMessages(true), 'withFinishWhenNoMessages', $reason],
            [PollingMetadata::create('async')->withCron('* * * * *'), 'withCron', $schedule],
            [PollingMetadata::create('async')->withCronExpression("'* * * * *'"), 'withCronExpression', $schedule],
            [PollingMetadata::create('async')->withFixedRateInMilliseconds(5), 'withFixedRateInMilliseconds', $schedule],
            [PollingMetadata::create('async')->withFixedRateExpression('5'), 'withFixedRateExpression', $schedule],
            [PollingMetadata::create('async')->withInitialDelayInMilliseconds(5), 'withInitialDelayInMilliseconds', $schedule],
            [PollingMetadata::create('async')->withMaxMessagePerPoll(5), 'withMaxMessagePerPoll', $schedule],
            [PollingMetadata::create('async')->withTriggerReferenceName('trigger'), 'withTriggerReferenceName', $schedule],
            [PollingMetadata::create('async')->withTaskExecutorName('executor'), 'withTaskExecutorName', $schedule],
            [PollingMetadata::create('async')->withEnabledErrorChannel(false), 'withEnabledErrorChannel', 'a failed message goes to its error channel, or is logged and lost: inside the sending process there is no consumer to stop with the failure.'],
            [PollingMetadata::create('async')->withConnectionRetryTemplate(RetryTemplateBuilder::fixedBackOff(1)), 'withConnectionRetryTemplate', 'it keeps its messages in the memory of the sending process, so there is no connection to retry.'],
            [PollingMetadata::create('async')->withPolledChannelName('other'), 'withPolledChannelName', 'it consumes only its own channel, in the process that sent the message.'],
            [PollingMetadata::create('async')->withStopOnError(true), 'withStopOnError', $reason],
            [PollingMetadata::create('async')->withHandledMessageLimit(1), 'withHandledMessageLimit', $reason],
            [PollingMetadata::create('async')->withExecutionTimeLimitInMilliseconds(1), 'withExecutionTimeLimitInMilliseconds', $reason],
            [PollingMetadata::create('async')->withExecutionAmountLimit(1), 'withExecutionAmountLimit', $reason],
            [PollingMetadata::create('async')->withMemoryLimitInMegaBytes(64), 'withMemoryLimitInMegaBytes', "it is consumed inside the sending process, which is not Ecotone's to stop when memory runs high."],
        ];
    }

    public function test_a_message_of_a_handler_with_higher_priority_is_handled_before_the_ones_waiting(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('order.standard', endpointId: 'order.standard.endpoint')]
            public function standard(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority(5)]
            #[Asynchronous('async')]
            #[CommandHandler('order.urgent', endpointId: 'order.urgent.endpoint')]
            public function urgent(string $order): void
            {
                $this->handled[] = $order;
            }

            #[Priority(-1)]
            #[Asynchronous('async')]
            #[CommandHandler('order.whenever', endpointId: 'order.whenever.endpoint')]
            public function whenever(string $order): void
            {
                $this->handled[] = $order;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static function () use ($ecotone): void {
            $ecotone->sendCommandWithRouting('order.whenever', 'decaf');
            $ecotone->sendCommandWithRouting('order.standard', 'espresso');
            $ecotone->sendCommandWithRouting('order.urgent', 'flat white');
            $ecotone->sendCommandWithRouting('order.standard', 'latte');
            $ecotone->sendCommandWithRouting('order.urgent', 'cortado');
        });

        $this->assertSame(['flat white', 'cortado', 'espresso', 'latte', 'decaf'], $handler->handled);
    }

    public function test_priority_on_the_class_of_a_handler_and_priority_sent_in_metadata_decide_the_order(): void
    {
        $urgent = new #[Priority(5)] class {
            public array $handled = [];

            #[Asynchronous('async')]
            #[CommandHandler('order.urgent', endpointId: 'order.urgent.endpoint')]
            public function urgent(string $order): void
            {
                $this->handled[] = $order;
            }
        };
        $standard = new class ($urgent) {
            public function __construct(private object $urgent)
            {
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.standard', endpointId: 'order.standard.endpoint')]
            public function standard(string $order): void
            {
                $this->urgent->handled[] = $order;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$urgent, $standard], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static function () use ($ecotone): void {
            $ecotone->sendCommandWithRouting('order.standard', 'espresso');
            $ecotone->sendCommandWithRouting('order.urgent', 'flat white');
            $ecotone->sendCommandWithRouting('order.standard', 'latte', metadata: [MessageHeaders::PRIORITY => 10]);
        });

        $this->assertSame(['latte', 'flat white', 'espresso'], $urgent->handled);
    }

    #[DataProvider('unsupported_delivery_attributes')]
    public function test_unsupported_delivery_attributes_are_refused_at_bootstrap(object $handler, string $attribute, string $reason): void
    {
        $this->expectException(ConfigurationException::class);
        $class = $handler::class;
        $this->expectExceptionMessage("Coroutine message channel `async` does not support #[{$attribute}] on handler `{$class}::handle` (endpoint `handle.endpoint`): {$reason} Remove #[{$attribute}] from this handler, or use a channel that honours it.");

        EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async')], licenceKey: LicenceTesting::VALID_LICENCE);
    }

    public static function unsupported_delivery_attributes(): array
    {
        return [
            [new class () {
                #[TimeToLive(100)]
                #[Asynchronous('async')]
                #[CommandHandler('handle', endpointId: 'handle.endpoint')]
                public function handle(string $payload): void
                {
                }
            }, 'TimeToLive', 'messages in this queue do not expire.'],
            [new #[TimeToLive(100)] class {
                #[Asynchronous('async')]
                #[CommandHandler('handle', endpointId: 'handle.endpoint')]
                public function handle(string $payload): void
                {
                }
            }, 'TimeToLive', 'messages in this queue do not expire.'],
        ];
    }

    public function test_failure_logs_keep_each_coroutines_endpoint_and_message(): void
    {
        $logger = new class () extends AbstractLogger {
            public array $records = [];
            public int $failures = 0;
            private Coroutine\Channel $release;

            public function __construct()
            {
                $this->release = new Coroutine\Channel();
            }

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if ($level === 'critical' && isset($context['exception'])) {
                    $this->failures++;
                    if ($this->failures === 2) {
                        $this->release->close();
                    } else {
                        $this->release->pop();
                    }
                }
                if (isset($context['endpoint_id'])) {
                    $this->records[$context['message_id']] = $context['endpoint_id'];
                }
            }
        };
        $handler = new class () {
            #[Asynchronous('async')]
            #[CommandHandler('first', endpointId: 'first.endpoint')]
            public function first(string $payload): void
            {
                throw new RuntimeException('first failed');
            }

            #[Asynchronous('async')]
            #[CommandHandler('second', endpointId: 'second.endpoint')]
            public function second(string $payload): void
            {
                throw new RuntimeException('second failed');
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler, 'logger' => $logger], extensionObjects: [CoroutineMessageChannelBuilder::create('async')->withCoroutines(2), InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static function () use ($ecotone): void {
            $ecotone->sendCommandWithRouting('first', 'payload', metadata: [MessageHeaders::MESSAGE_ID => 'a']);
            $ecotone->sendCommandWithRouting('second', 'payload', metadata: [MessageHeaders::MESSAGE_ID => 'b']);
        });

        ksort($logger->records);
        $this->assertSame(2, $logger->failures);
        $this->assertSame(['a' => 'first.endpoint', 'b' => 'second.endpoint'], $logger->records);
    }

    public function test_parts_of_a_split_command_handler_run_on_the_channel(): void
    {
        $handler = new class () {
            public array $handled = [];

            #[CommandHandler('import', endpointId: 'import.handler', outputChannelName: 'import.row')]
            #[Splitter]
            public function import(array $rows): array
            {
                return $rows;
            }

            #[Asynchronous('rows')]
            #[InternalHandler('import.row', endpointId: 'import.row.handler')]
            public function row(int $row): void
            {
                $this->handled[$row] = Coroutine::getCid();
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('rows')], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);
        $sender = 0;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$sender): void {
            $sender = Coroutine::getCid();
            $ecotone->sendCommandWithRouting('import', [1, 2, 3]);
        });

        $this->assertSame([1, 2, 3], array_keys($handler->handled));
        $this->assertNotContains($sender, $handler->handled);
    }

    public function test_a_split_command_handler_on_the_channel_sends_its_parts_to_handlers_on_the_channel(): void
    {
        $handler = new class () {
            public array $handled = [];
            public int $splitter = 0;

            #[Asynchronous('imports')]
            #[CommandHandler('import', endpointId: 'import.handler', outputChannelName: 'import.row')]
            #[Splitter]
            public function import(array $rows): array
            {
                $this->splitter = Coroutine::getCid();

                return $rows;
            }

            #[Asynchronous('imports')]
            #[InternalHandler('import.row', endpointId: 'import.row.handler')]
            public function row(int $row): void
            {
                $this->handled[$row] = Coroutine::getCid();
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('imports')], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);
        $sender = 0;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$sender): void {
            $sender = Coroutine::getCid();
            $ecotone->sendCommandWithRouting('import', [1, 2, 3]);
        });

        $this->assertNotSame($sender, $handler->splitter);
        $this->assertSame([1, 2, 3], array_keys($handler->handled));
        $this->assertNotContains($sender, $handler->handled);
    }

    public function test_parts_of_a_split_command_handler_handled_on_the_channel_are_gathered_on_the_channel(): void
    {
        $handler = new class () {
            public array $gathered = [];
            public array $workers = [];

            #[CommandHandler('import', endpointId: 'import.handler', outputChannelName: 'import.row')]
            #[Splitter(gatherChannelName: 'import.summary')]
            public function import(array $rows): array
            {
                return $rows;
            }

            #[Asynchronous('rows')]
            #[InternalHandler('import.row', endpointId: 'import.row.handler')]
            public function row(int $row): int
            {
                $this->workers[] = Coroutine::getCid();
                usleep(1000 * (4 - $row % 4));

                return $row * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('import.summary', endpointId: 'import.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = [$parts->results, $parts->originalPayload, $parts->releaseReason, Coroutine::getCid()];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('rows'), CoroutineMessageChannelBuilder::create('summaries')], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('import', [1, 2, 3]));

        $this->assertCount(1, $handler->gathered);
        $this->assertSame([1 => 2, 2 => 4, 3 => 6], $handler->gathered[0][0]);
        $this->assertSame([1, 2, 3], $handler->gathered[0][1]);
        $this->assertSame(GatheredReleaseReason::ALL_PARTS_ACCOUNTED_FOR, $handler->gathered[0][2]);
        $this->assertNotContains($handler->gathered[0][3], $handler->workers);
    }

    public function test_a_split_command_handler_and_its_parts_share_the_channel_and_are_gathered_on_a_channel_of_one_coroutine(): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[Asynchronous('imports')]
            #[CommandHandler('import', endpointId: 'import.handler', outputChannelName: 'import.row')]
            #[Splitter(gatherChannelName: 'import.summary')]
            public function import(array $rows): array
            {
                return $rows;
            }

            #[Asynchronous('imports')]
            #[InternalHandler('import.row', endpointId: 'import.row.handler')]
            public function row(int $row): int
            {
                usleep(1000 * (4 - $row % 4));

                return $row * 2;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('import.summary', endpointId: 'import.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = $parts->results;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('imports'), CoroutineMessageChannelBuilder::create('summaries')->withCoroutines(1)], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(
            static fn () => $ecotone->sendCommandWithRouting('import', [1, 2, 3]),
            static fn () => $ecotone->sendCommandWithRouting('import', [10, 20]),
        );

        $this->assertEqualsCanonicalizing([[1 => 2, 2 => 4, 3 => 6], [1 => 20, 2 => 40]], $handler->gathered);
    }

    public function test_an_empty_split_of_a_command_handler_is_gathered_on_the_channel(): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('import', endpointId: 'import.handler', outputChannelName: 'import.row')]
            #[Splitter(gatherChannelName: 'import.summary')]
            public function import(array $rows): array
            {
                return $rows;
            }

            #[Asynchronous('rows')]
            #[InternalHandler('import.row', endpointId: 'import.row.handler')]
            public function row(int $row): int
            {
                return $row;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('import.summary', endpointId: 'import.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = [$parts->size, $parts->results];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('rows'), CoroutineMessageChannelBuilder::create('summaries')], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('import', []));

        $this->assertSame([[0, []]], $handler->gathered);
    }

    public function test_a_gathering_timeout_on_the_channel_releases_the_parts_that_arrived(): void
    {
        $handler = new class () {
            public array $gathered = [];

            #[CommandHandler('import', endpointId: 'import.handler', outputChannelName: 'import.row')]
            #[Splitter(gatherChannelName: 'import.summary')]
            public function import(array $rows): array
            {
                return $rows;
            }

            #[Asynchronous('rows')]
            #[InternalHandler('import.row', endpointId: 'import.row.handler')]
            public function row(int $row): int
            {
                if ($row === 2) {
                    throw new RuntimeException('row failed');
                }

                return $row * 2;
            }

            #[Gathered(timeout: new Duration(milliseconds: 20))]
            #[Asynchronous('summaries')]
            #[InternalHandler('import.summary', endpointId: 'import.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
                $this->gathered[] = [$parts->results, $parts->missingPartNumbers, $parts->releaseReason];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('rows'), CoroutineMessageChannelBuilder::create('summaries'), InstantRetryConfiguration::createWithDefaults()->withAsynchronousEndpointsRetry(false)], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('import', [1, 2, 3]));

        $this->assertSame([[[1 => 2, 3 => 6], [2], GatheredReleaseReason::TIMEOUT]], $handler->gathered);
    }

    public function test_the_channel_of_a_collected_handler_handles_one_message_at_a_time_when_no_coroutines_are_stated(): void
    {
        $handler = new class () {
            public int $active = 0;
            public int $mostAtOnce = 0;

            #[Asynchronous('search')]
            #[CommandHandler('archive', endpointId: 'archive.handler')]
            public function archive(): void
            {
                $this->active++;
                $this->mostAtOnce = max($this->mostAtOnce, $this->active);
                usleep(1000);
                $this->active--;
            }

            #[Collected(maxSize: 2)]
            #[Asynchronous('search')]
            #[CommandHandler('product.index', endpointId: 'product.index.handler')]
            public function index(CollectedMessages $changes): void
            {
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('search')], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(...array_fill(0, 3, static fn () => $ecotone->sendCommandWithRouting('archive')));

        $this->assertSame(1, $handler->mostAtOnce);
    }

    public function test_a_projection_run_whose_batches_and_batch_reports_share_a_channel_stated_with_several_coroutines_is_refused_at_bootstrap(): void
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream'), ProjectionRebuild(asyncChannelName: 'rebuild_channel')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            'Coroutine message channel `rebuild_channel` is registered with withCoroutines(4), which the batch reports of the rebuild of projection `orders` cannot be consumed with: '
            . "batches finishing together would be recorded in their run at the same time, all but one would lose the run's optimistic write on every attempt until the instant retries run out, and a run missing those batches never completes. "
            . "Leave withCoroutines() out of CoroutineMessageChannelBuilder::create('rebuild_channel'), the channel then handles one message at a time, the batches included; "
            . "or keep withCoroutines(4) for the batches and name a channel of their own for the batch reports as batchCompletionChannelName of #[ProjectionRebuild], registered with CoroutineMessageChannelBuilder::create('rebuild_channel_batch_reports')."
        );

        EcotoneLite::bootstrapFlowTesting([], [$projection], extensionObjects: [CoroutineMessageChannelBuilder::create('rebuild_channel')->withCoroutines(4)], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);
    }

    public function test_a_projection_run_whose_batch_reports_have_a_channel_stated_with_several_coroutines_is_refused_at_bootstrap(): void
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream'), ProjectionBackfill(asyncChannelName: 'backfill_channel', batchCompletionChannelName: 'backfill_reports')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage(
            'Coroutine message channel `backfill_reports` is registered with withCoroutines(2), which the batch reports of the backfill of projection `orders` cannot be consumed with: '
            . "batches finishing together would be recorded in their run at the same time, all but one would lose the run's optimistic write on every attempt until the instant retries run out, and a run missing those batches never completes. "
            . "Leave withCoroutines() out of CoroutineMessageChannelBuilder::create('backfill_reports'), the channel of the batch reports then handles one message at a time, and the batches stay handled at once on `backfill_channel`."
        );

        EcotoneLite::bootstrapFlowTesting(
            [],
            [$projection],
            extensionObjects: [CoroutineMessageChannelBuilder::create('backfill_channel')->withCoroutines(4), CoroutineMessageChannelBuilder::create('backfill_reports')->withCoroutines(2)],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_a_projection_run_boots_with_its_batch_reports_on_a_channel_registered_without_stating_coroutines(): void
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream'), ProjectionRebuild(asyncChannelName: 'rebuild_channel', batchCompletionChannelName: 'rebuild_channel_batch_reports')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [],
            [$projection],
            extensionObjects: [CoroutineMessageChannelBuilder::create('rebuild_channel')->withCoroutines(4), CoroutineMessageChannelBuilder::create('rebuild_channel_batch_reports')],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $this->assertSame([], $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('orders.rebuild'));
    }

    public function test_a_projection_run_boots_with_batches_and_batch_reports_sharing_a_channel_registered_without_stating_coroutines(): void
    {
        $projection = new #[Projection('orders'), FromStream('orders_stream'), ProjectionRebuild(asyncChannelName: 'rebuild_channel')] class () {
            #[EventHandler('order.placed')]
            public function whenPlaced(array $event): void
            {
            }
        };

        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$projection], extensionObjects: [CoroutineMessageChannelBuilder::create('rebuild_channel')], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);

        $this->assertSame([], $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('orders.rebuild'));
    }

    public function test_rebuild_on_a_channel_registered_without_stating_coroutines_executes_its_batches_one_at_a_time_and_completes_once(): void
    {
        $projection = new #[Projection('course_seats'), FromTaggedStream('course'), Partitioned, ProjectionRebuild(partitionBatchSize: 1, asyncChannelName: 'rebuild_channel')] class () {
            private int $definedAtOnce = 0;
            public int $mostDefinedAtOnce = 0;
            public array $defined = [];

            #[EventHandler(endpointId: 'course_seats.defined')]
            public function whenDefined(CoroutineCourseDefined $event): void
            {
                $this->definedAtOnce++;
                $this->mostDefinedAtOnce = max($this->mostDefinedAtOnce, $this->definedAtOnce);
                usleep(20_000);
                $this->defined[] = $event->courseId;
                $this->definedAtOnce--;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class, CoroutineCourseDefined::class],
            containerOrAvailableServices: [$projection],
            extensionObjects: [CoroutineMessageChannelBuilder::create('rebuild_channel'), DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->withEvents([new CoroutineCourseDefined('course-1'), new CoroutineCourseDefined('course-2'), new CoroutineCourseDefined('course-3')]);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'course_seats']));

        sort($projection->defined);
        $this->assertSame(['course-1', 'course-2', 'course-3'], $projection->defined);
        $this->assertSame(1, $projection->mostDefinedAtOnce);
        $this->assertSame([], $ecotone->getGateway(GatheredGroups::class)->listOpenGroups('course_seats.rebuild'));
        $this->assertSame([[3, 3, [], 0]], array_map(static fn (array $group): array => [$group['expectedSize'], $group['recorded'], $group['missingPartNumbers'], $group['latePartCount']], $ecotone->getGateway(GatheredGroups::class)->listClosedGroups('course_seats.rebuild')));
    }

    public function test_rebuild_executes_its_batches_at_once_while_the_channel_of_its_batch_reports_registered_without_stating_coroutines_handles_one_message_at_a_time(): void
    {
        $projection = new #[Projection('course_seats'), FromTaggedStream('course'), Partitioned, ProjectionRebuild(partitionBatchSize: 1, asyncChannelName: 'rebuild_channel', batchCompletionChannelName: 'rebuild_reports')] class () {
            private int $definedAtOnce = 0;
            public int $mostDefinedAtOnce = 0;

            #[EventHandler(endpointId: 'course_seats.defined')]
            public function whenDefined(CoroutineCourseDefined $event): void
            {
                $this->definedAtOnce++;
                $this->mostDefinedAtOnce = max($this->mostDefinedAtOnce, $this->definedAtOnce);
                usleep(20_000);
                $this->definedAtOnce--;
            }
        };
        $audit = new class () {
            private int $auditedAtOnce = 0;
            public int $mostAuditedAtOnce = 0;

            #[Asynchronous('rebuild_reports')]
            #[CommandHandler('course_seats.audit', endpointId: 'course_seats.audit.endpoint')]
            public function audit(string $course): void
            {
                $this->auditedAtOnce++;
                $this->mostAuditedAtOnce = max($this->mostAuditedAtOnce, $this->auditedAtOnce);
                usleep(20_000);
                $this->auditedAtOnce--;
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$projection::class, $audit::class, CoroutineCourseDefined::class],
            containerOrAvailableServices: [$projection, $audit],
            extensionObjects: [CoroutineMessageChannelBuilder::create('rebuild_channel')->withCoroutines(4), CoroutineMessageChannelBuilder::create('rebuild_reports'), DynamicConsistencyBoundaryConfiguration::createWithDefaults()],
            enabledModules: [],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->withEvents([new CoroutineCourseDefined('course-1'), new CoroutineCourseDefined('course-2'), new CoroutineCourseDefined('course-3')]);

        CoroutineTesting::runAtOnce(
            static fn () => $ecotone->runConsoleCommand('ecotone:projection:rebuild', ['name' => 'course_seats']),
            ...array_fill(0, 3, static fn () => $ecotone->sendCommandWithRouting('course_seats.audit', 'course-1')),
        );

        $this->assertSame(3, $projection->mostDefinedAtOnce);
        $this->assertSame(1, $audit->mostAuditedAtOnce);
        $this->assertSame([[3, 3, [], 0]], array_map(static fn (array $group): array => [$group['expectedSize'], $group['recorded'], $group['missingPartNumbers'], $group['latePartCount']], $ecotone->getGateway(GatheredGroups::class)->listClosedGroups('course_seats.rebuild')));
    }

    #[DataProvider('channels_registered_with_several_coroutines')]
    public function test_a_gathered_handler_on_a_channel_of_several_coroutines_is_refused_at_bootstrap(CoroutineMessageChannelBuilder $channel, int $coroutines): void
    {
        $handler = new class () {
            #[CommandHandler('import', endpointId: 'import.handler', outputChannelName: 'import.row')]
            #[Splitter(gatherChannelName: 'import.summary')]
            public function import(array $rows): array
            {
                return $rows;
            }

            #[InternalHandler('import.row', endpointId: 'import.row.handler')]
            public function row(int $row): int
            {
                return $row;
            }

            #[Gathered]
            #[Asynchronous('summaries')]
            #[InternalHandler('import.summary', endpointId: 'import.summary.handler')]
            public function summarize(GatheredParts $parts): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage("Coroutine message channel `summaries` is registered with withCoroutines({$coroutines}), which #[Gathered] handler `" . $handler::class . "::summarize` (endpoint `import.summary.handler`) cannot be consumed with: parts finishing together would be recorded in their group at the same time, all but one would lose the group's optimistic write on every attempt until the instant retries run out, and a group missing those parts is never gathered. Leave withCoroutines() out of CoroutineMessageChannelBuilder::create('summaries'), the channel of a gathered handler then handles one message at a time, and keep the handlers doing the work of the parts on another channel; or move the gathered handler to a channel consumed with ecotone:run without its coroutines option.");

        EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [$channel], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);
    }

    public static function channels_registered_with_several_coroutines(): array
    {
        return [
            'two coroutines' => [CoroutineMessageChannelBuilder::create('summaries')->withCoroutines(2), 2],
            'as many as other channels run by default' => [CoroutineMessageChannelBuilder::create('summaries')->withCoroutines(CoroutineMessageChannelBuilder::DEFAULT_COROUTINES), CoroutineMessageChannelBuilder::DEFAULT_COROUTINES],
        ];
    }

    public function test_messages_sent_at_once_are_collected_on_the_channel_into_one_batch(): void
    {
        $handler = new class () {
            public array $batches = [];

            #[Collected(maxSize: 3)]
            #[Asynchronous('search')]
            #[CommandHandler('product.index', endpointId: 'product.index.handler')]
            public function index(CollectedMessages $changes): void
            {
                $this->batches[] = [array_column($changes->messages, 'payload'), $changes->releaseReason, Coroutine::getCid()];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('search')], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);
        $senders = [];

        CoroutineTesting::runAtOnce(...array_map(static fn (int $product) => static function () use ($ecotone, $product, &$senders): void {
            $senders[] = Coroutine::getCid();
            $ecotone->sendCommandWithRouting('product.index', $product);
        }, [1, 2, 3, 4]));

        $this->assertCount(1, $handler->batches);
        $this->assertSame([1, 2, 3], $handler->batches[0][0]);
        $this->assertSame(CollectedReleaseReason::MAX_SIZE_REACHED, $handler->batches[0][1]);
        $this->assertNotContains($handler->batches[0][2], $senders);
    }

    public function test_messages_collected_on_the_channel_are_released_when_the_waiting_limit_passes(): void
    {
        $handler = new class () {
            public array $batches = [];

            #[Collected(maxWait: new Duration(milliseconds: 20))]
            #[Asynchronous('search')]
            #[CommandHandler('product.index', endpointId: 'product.index.handler')]
            public function index(CollectedMessages $changes): void
            {
                $this->batches[] = [array_column($changes->messages, 'payload'), $changes->releaseReason];
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('search')], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE, initialTime: new DateTimeImmutable('2026-03-01 12:00:00'));
        $ecotone->whenWaiting(static function (DateTimeImmutable $now) use ($ecotone): void {
            $ecotone->changeTimeTo($now);
        });

        CoroutineTesting::runAtOnce(static function () use ($ecotone): void {
            $ecotone->sendCommandWithRouting('product.index', 1);
            $ecotone->sendCommandWithRouting('product.index', 2);
        });

        $this->assertSame([[[1, 2], CollectedReleaseReason::MAX_WAIT_REACHED]], $handler->batches);
    }

    public function test_messages_collected_on_the_channel_are_batched_by_their_key(): void
    {
        $handler = new class () {
            public array $batches = [];

            #[Collected(maxSize: 2, groupBy: "headers['tenant']")]
            #[Asynchronous('search')]
            #[CommandHandler('product.index', endpointId: 'product.index.handler')]
            public function index(CollectedMessages $changes): void
            {
                $this->batches[$changes->groupKey] = array_column($changes->messages, 'payload');
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('search')], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);

        CoroutineTesting::runAtOnce(
            static fn () => $ecotone->sendCommandWithRouting('product.index', 1, metadata: ['tenant' => 'a']),
            static fn () => $ecotone->sendCommandWithRouting('product.index', 2, metadata: ['tenant' => 'b']),
            static fn () => $ecotone->sendCommandWithRouting('product.index', 3, metadata: ['tenant' => 'a']),
            static fn () => $ecotone->sendCommandWithRouting('product.index', 4, metadata: ['tenant' => 'b']),
        );

        $this->assertSame(['a' => [1, 3], 'b' => [2, 4]], $handler->batches);
    }

    public function test_a_collected_handler_on_a_channel_of_several_coroutines_is_refused_at_bootstrap(): void
    {
        $handler = new class () {
            #[Collected(maxSize: 3)]
            #[Asynchronous('search')]
            #[CommandHandler('product.index', endpointId: 'product.index.handler')]
            public function index(CollectedMessages $changes): void
            {
            }
        };

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Coroutine message channel `search` is registered with withCoroutines(3), which #[Collected] handler `' . $handler::class . "::index` (endpoint `product.index.handler`) cannot be consumed with: messages arriving together would be recorded in their batch at the same time, all but one would lose the batch's optimistic write on every attempt until the instant retries run out, and those messages are missing from the batch. Leave withCoroutines() out of CoroutineMessageChannelBuilder::create('search'), the channel of a collected handler then handles one message at a time, and keep handlers that should run at once on another channel; or move the collected handler to a channel consumed with ecotone:run without its coroutines option.");

        EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('search')->withCoroutines(3)], enabledModules: [], licenceKey: LicenceTesting::VALID_LICENCE);
    }

    public function test_a_sender_on_a_fiber_outside_a_coroutine_is_refused(): void
    {
        $ecotone = $this->bootstrap_channel();
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('Coroutine message channel `async` cannot send outside a Swoole or OpenSwoole coroutine. This can happen in a console command, a consumer started without --coroutines, or an HTTP server with enable_coroutine disabled. For HTTP requests set enable_coroutine=true on the server; for a sending consumer run ecotone:run <source-channel> --coroutines=N; for a console command run the command inside a Swoole or OpenSwoole coroutine. In tests, limit the #[ServiceContext] method returning CoroutineMessageChannelBuilder to the environments that run on Swoole or OpenSwoole, for example #[Environment([\'prod\', \'dev\'])], register SimpleMessageChannelBuilder::createQueueChannel(\'async\') in the test environment and call the flow test support\'s run(\'async\'). An uncaught send failure rolls back the sender\'s Ecotone transaction.');

        (new Fiber(static fn () => $ecotone->sendCommandWithRouting('handle', 'payload')))->start();
    }

    public static function concurrency_limits(): array
    {
        return [[2, 8], [CoroutineMessageChannelBuilder::DEFAULT_COROUTINES, CoroutineMessageChannelBuilder::DEFAULT_COROUTINES + 5]];
    }

    private function bootstrap_channel(array $extensions = []): FlowTestSupport
    {
        $handler = new class () {
            #[Asynchronous('async')]
            #[CommandHandler('handle', endpointId: 'handle.endpoint')]
            public function handle(string $payload): void
            {
            }
        };
        return EcotoneLite::bootstrapFlowTesting([], [$handler], extensionObjects: [CoroutineMessageChannelBuilder::create('async'), ...$extensions], licenceKey: LicenceTesting::VALID_LICENCE);
    }
}

final class CoroutineChannelOrderWasPlaced
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class CoroutineChannelOrderWasPaid
{
    public function __construct(public readonly string $orderId)
    {
    }
}

final class CoroutineChannelCommand
{
    public function __construct(public readonly Closure $callback)
    {
    }
}

#[ErrorChannel('failures')]
interface CoroutineChannelCommandBusWithErrorChannel extends CommandBus
{
}

interface CoroutineChannelGateway
{
    #[MessageGateway('gateway.input')]
    public function dispatch(string $payload): void;
}

final readonly class CoroutineCourseDefined
{
    public function __construct(#[EventTag('course')] public string $courseId)
    {
    }
}
