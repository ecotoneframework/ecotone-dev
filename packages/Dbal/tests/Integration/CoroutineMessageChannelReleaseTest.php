<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\DelayedRetry;
use Ecotone\Api\Attribute\Header;
use Ecotone\Api\Attribute\Headers;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\Attribute\DbalTransaction;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\ExtensionObject\CoroutineMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ErrorHandlerConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\RetryTemplateBuilder;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Tracing\Span;
use Ecotone\Api\Tracing\SpanRecorder;
use Ecotone\Api\Tracing\TracingConfiguration;
use Ecotone\Test\ChannelRefusingSends;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Swoole\Coroutine;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
#[RequiresMethod(Coroutine::class, 'create')]
final class CoroutineMessageChannelReleaseTest extends TestCase
{
    #[DataProvider('databases')]
    public function test_a_message_that_fails_after_the_commit_goes_to_the_dead_letter_and_the_command_is_stored_once(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => PHP_INT_MAX];
        $result = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$result): void {
            $result = $ecotone->getGateway(CommandBus::class)->sendWithRouting('orders.place', [1, 2, 3]);
        });

        $this->assertSame(['placed 1, 2, 3', 1, [1, 2, 3], [1, 3]], [$result, $orders->attempts, $stored(), $orders->notified]);
        $this->assertSame(['order 2 is refused'], self::failures_of($ecotone->getGateway(DeadLetterGateway::class)));
    }

    #[DataProvider('databases')]
    public function test_a_message_that_fails_after_the_commit_is_logged_without_an_error_channel_and_the_command_is_stored_once(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored, $logger] = $this->bootstrap_orders($databaseDsn, [ServiceConfiguration::createWithDefaults()]);
        $orders->refusals = [2 => PHP_INT_MAX];

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));

        $this->assertSame([1, [1, 2, 3], [1, 3]], [$orders->attempts, $stored(), $orders->notified]);
        $this->assertSame([RuntimeException::class], $logger->lost);
        $this->assertSame(0, $ecotone->getGateway(DeadLetterGateway::class)->count());
    }

    #[DataProvider('databases')]
    public function test_an_interceptor_that_fails_only_once_does_not_run_the_stored_command_again(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => 1];

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));

        $this->assertSame([1, [1, 2, 3], [1, 3]], [$orders->attempts, $stored(), $orders->notified]);
        $this->assertSame(['order 2 is refused'], self::failures_of($ecotone->getGateway(DeadLetterGateway::class)));
    }

    #[DataProvider('databases')]
    public function test_a_message_that_fails_after_a_business_interface_stored_its_work_does_not_fail_the_call(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => PHP_INT_MAX];
        $result = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$result): void {
            $result = $ecotone->getGateway(ReleasedOrdersGateway::class)->place([1, 2, 3]);
        });

        $this->assertSame(['placed 1, 2, 3', 1, [1, 2, 3], [1, 3]], [$result, $orders->attempts, $stored(), $orders->notified]);
        $this->assertSame(1, $ecotone->getGateway(DeadLetterGateway::class)->count());
    }

    #[DataProvider('databases')]
    public function test_a_message_that_fails_after_a_console_command_stored_its_work_does_not_fail_the_console_command(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => PHP_INT_MAX];

        CoroutineTesting::runAtOnce(static fn () => $ecotone->runConsoleCommand('orders.place.console', ['first' => 1]));

        $this->assertSame([1, [1, 2, 3], [1, 3]], [$orders->attempts, $stored(), $orders->notified]);
        $this->assertSame(1, $ecotone->getGateway(DeadLetterGateway::class)->count());
    }

    #[DataProvider('databases')]
    public function test_a_consumed_message_whose_handler_succeeded_is_acknowledged_and_its_delayed_retry_and_dead_letter_get_nothing(string $databaseDsn): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders($databaseDsn);
        $orders->refusals = [2 => PHP_INT_MAX];
        $ecotone->sendCommandWithRouting('orders.place.async', [1, 2, 3]);
        $consume = static fn () => $ecotone->runConsoleCommand('ecotone:run', ['consumerName' => 'orders', 'finishWhenNoMessages' => true, 'coroutines' => 2]);

        $consume();
        $consume();

        $this->assertSame([1, [1, 2, 3], [1, 3]], [$orders->attempts, $stored(), $orders->notified]);
        $this->assertSame([], $orders->consumedFailures);
        $this->assertSame(['order 2 is refused'], self::failures_of($ecotone->getGateway(DeadLetterGateway::class)));
    }

    #[RequiresPhpExtension('swoole')]
    #[Group('swoole')]
    public function test_a_commit_that_fails_fails_the_command_and_sends_nothing(): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders(databaseDsn: (string) (str_starts_with((string) getenv('DATABASE_DSN'), 'pgsql') ? getenv('DATABASE_DSN') : getenv('SECONDARY_DATABASE_DSN')), checkedAtTheCommit: true);
        $failure = null;

        CoroutineTesting::runAtOnce(static function () use ($ecotone, &$failure): void {
            try {
                $ecotone->sendCommandWithRouting('orders.place', [1, 1]);
            } catch (Throwable $exception) {
                $failure = $exception;
            }
        });

        $this->assertNotNull($failure);
        $this->assertSame([[], []], [$stored(), $orders->notified]);
        $this->assertSame(0, $ecotone->getGateway(DeadLetterGateway::class)->count());
    }

    #[DataProvider('ways_to_replay')]
    public function test_a_replay_of_a_message_an_interceptor_refused_asks_every_interceptor_again_and_then_handles_it(bool $inACoroutine, bool $byConsoleCommand): void
    {
        [$ecotone, $orders, $stored] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'));
        $orders->refusals = [2 => PHP_INT_MAX];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $replay = static fn () => $byConsoleCommand
            ? $ecotone->runConsoleCommand('ecotone:deadletter:replay', ['messageId' => $deadLetter->list(10, 0)[0]->getMessageId()])
            : $deadLetter->replay($deadLetter->list(10, 0)[0]->getMessageId());
        $orders->steps = [];

        $inACoroutine ? CoroutineTesting::runAtOnce($replay) : $replay();

        $this->assertSame([[1, 3], ['5 of 2', '1 of 2']], [$orders->notified, $orders->steps]);
        $this->assertSame(['order 2 is refused'], self::failures_of($deadLetter));

        $orders->refusals = [];
        $orders->steps = [];
        $inACoroutine ? CoroutineTesting::runAtOnce($replay) : $replay();

        $this->assertSame([[1, 2, 3], ['5 of 2', '1 of 2', '-1 of 2', 'handled 2'], 0], [$orders->notified, $orders->steps, $deadLetter->count()]);
        $this->assertSame([1, [1, 2, 3]], [$orders->attempts, $stored()]);
        $this->assertSame([false, false, false], $orders->headerSeen);
    }

    public static function ways_to_replay(): iterable
    {
        yield 'gateway in a plain process' => [false, false];
        yield 'gateway inside a coroutine' => [true, false];
        yield 'console command in a plain process' => [false, true];
        yield 'console command inside a coroutine' => [true, true];
    }

    public function test_a_replay_of_all_messages_goes_on_behind_one_an_interceptor_refuses_again_and_asks_for_that_one_at_the_next_replay(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'));
        $orders->refusals = [2 => PHP_INT_MAX, 3 => 1, 4 => 1];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3, 4]));
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->assertSame([[1], 3], [$orders->notified, $deadLetter->count()]);
        $orders->checked = 0;

        $deadLetter->replayAll();
        $this->assertSame([[1, 3, 4], 3, ['order 2 is refused']], [$orders->notified, $orders->checked, self::failures_of($deadLetter)]);
        $orders->refusals = [];
        $deadLetter->replayAll();

        $this->assertSame([[1, 2, 3, 4], 4, 0], [$orders->notified, $orders->checked, $deadLetter->count()]);
    }

    public function test_a_replayed_message_whose_handler_fails_goes_back_to_the_dead_letter_and_its_next_replay_does_not_ask_the_interceptors(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'));
        $orders->refusals = [2 => 1];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $orders->failHandling = true;

        $deadLetter->replayAll();
        $this->assertSame([[], ['notifying about 2 failed']], [$orders->notified, self::failures_of($deadLetter)]);
        $orders->failHandling = false;
        $orders->steps = [];
        $deadLetter->replayAll();

        $this->assertSame([[2], ['handled 2'], 0], [$orders->notified, $orders->steps, $deadLetter->count()]);
    }

    public function test_a_replay_to_a_channel_the_operator_names_goes_there_without_asking_the_interceptors_of_the_coroutine_channel(): void
    {
        foreach (['elsewhere', 'async'] as $targetChannel) {
            [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'));
            $orders->refusals = [2 => PHP_INT_MAX];
            CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));
            $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
            $orders->steps = [];

            $deadLetter->replay($deadLetter->list(10, 0)[0]->getMessageId(), $targetChannel);
            if ($targetChannel === 'elsewhere') {
                $ecotone->run('elsewhere', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
            }

            $this->assertSame([[2], ['handled 2'], [false], 0], [$orders->notified, $orders->steps, $orders->headerSeen, $deadLetter->count()]);
        }
    }

    public function test_the_header_of_an_unsent_message_given_by_a_caller_is_ignored(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'));
        $orders->failHandling = true;
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting(routingKey: 'order.notify', command: 2, metadata: ['ecotone.coroutine_message_channel.not_sent' => '1']));
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $orders->failHandling = false;
        $orders->steps = [];

        $deadLetter->replayAll();

        $this->assertSame([[2], ['handled 2']], [$orders->notified, $orders->steps]);
        $this->assertNotContains(true, $orders->headerSeen);
    }

    public function test_a_delay_of_an_unsent_message_is_not_waited_for_at_its_replay(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'));
        $orders->refusals = [2 => 1];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting(routingKey: 'order.notify', command: 2, metadata: [MessageHeaders::DELIVERY_DELAY => 60_000]));
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->assertSame([[], ['order 2 is refused']], [$orders->notified, self::failures_of($deadLetter)]);

        $deadLetter->replayAll();

        $this->assertSame([[2], 0], [$orders->notified, $deadLetter->count()]);
    }

    public function test_a_message_that_fails_after_the_commit_goes_to_the_dead_letter_behind_delayed_retries_at_once(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'), [
            ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('retried'),
            ErrorHandlerConfiguration::createWithDeadLetterChannel(errorChannelName: 'retried', delayedRetryTemplate: RetryTemplateBuilder::fixedBackOff(1)->maxRetries(2), deadLetterChannel: DbalDeadLetterBuilder::STORE_CHANNEL),
        ]);
        $orders->refusals = [2 => PHP_INT_MAX];

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));

        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->assertSame([[1, 3], 3, ['order 2 is refused']], [$orders->notified, $orders->checked, self::failures_of($deadLetter)]);
        $orders->refusals = [];
        $deadLetter->replayAll();
        $this->assertSame([[1, 2, 3], 4, 0], [$orders->notified, $orders->checked, $deadLetter->count()]);
    }

    public function test_a_failure_after_the_channel_took_the_message_is_logged_and_the_dead_letter_gets_nothing(): void
    {
        [$ecotone, $orders, , $logger] = $this->bootstrap_orders(databaseDsn: (string) getenv('DATABASE_MYSQL'), extensionObjects: [
            ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            TracingConfiguration::createWithDefaults()->withSpanRecorder('failing_recorder'),
        ], recorder: $recorder = $this->recorder_failing_for_the_channel());
        $recorder->fails = true;

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));

        $this->assertSame([[2], [], [RuntimeException::class], 0], [$orders->notified, $logger->lost, $logger->handledAnyway, $ecotone->getGateway(DeadLetterGateway::class)->count()]);
    }

    public function test_an_interceptor_that_fails_behind_the_send_at_a_replay_returns_the_message_to_the_dead_letter_before_it_is_handled(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders(databaseDsn: (string) getenv('DATABASE_MYSQL'), extensionObjects: [
            ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            TracingConfiguration::createWithDefaults()->withSpanRecorder('failing_recorder'),
        ], recorder: $recorder = $this->recorder_failing_for_the_channel());
        $orders->refusals = [2 => 1];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));
        $recorder->fails = true;
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);

        $deadLetter->replayAll();

        $this->assertSame([[], ['recording failed']], [$orders->notified, self::failures_of($deadLetter)]);
    }

    public function test_a_message_the_send_retries_gave_to_the_error_channel_is_handled_by_its_replay_without_asking_the_interceptors(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'), [PollableChannelConfiguration::neverRetry('async')->withErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL)]);
        $orders->refusalsBehindTheSendRetries = [2];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->assertSame([[], 1], [$orders->notified, $deadLetter->count()]);
        $orders->steps = [];

        $deadLetter->replayAll();

        $this->assertSame([[2], ['handled 2'], 0], [$orders->notified, $orders->steps, $deadLetter->count()]);
    }

    #[DataProvider('durable_error_channels')]
    public function test_a_refused_message_on_a_queue_of_the_database_is_handled_by_another_process_once_the_interceptors_let_it_pass(string $databaseDsn, array $extensionObjects): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders($databaseDsn, $extensionObjects);
        $orders->refusals = [2 => PHP_INT_MAX];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));
        $this->assertSame([[1, 3], 3], [$orders->notified, $orders->checked]);
        [$consumer, $consumed] = $this->bootstrap_orders($databaseDsn, $extensionObjects);

        $consumer->run('failures_async', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame([[2], ['5 of 2', '1 of 2', '-1 of 2', 'handled 2'], [false]], [$consumed->notified, $consumed->steps, $consumed->headerSeen]);
        $this->assertSame(0, $consumer->getGateway(DeadLetterGateway::class)->count());
    }

    #[DataProvider('durable_error_channels')]
    public function test_a_refused_message_on_a_queue_of_the_database_that_is_refused_again_goes_to_the_dead_letter_and_its_replay_asks_again(string $databaseDsn, array $extensionObjects): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders($databaseDsn, $extensionObjects);
        $orders->refusals = [2 => PHP_INT_MAX];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2, 3]));
        [$consumer, $consumed] = $this->bootstrap_orders($databaseDsn, $extensionObjects);
        $consumed->refusals = [2 => 1];
        $deadLetter = $consumer->getGateway(DeadLetterGateway::class);
        $consume = static fn () => $consumer->run('failures_async', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $consume();
        $this->assertSame([[], 1, ['order 2 is refused']], [$consumed->notified, $consumed->checked, self::failures_of($deadLetter)]);
        $deadLetter->replayAll();
        $consume();

        $this->assertSame([[2], 2, 0], [$consumed->notified, $consumed->checked, $deadLetter->count()]);
    }

    public static function durable_error_channels(): iterable
    {
        foreach (self::databases() as $database => [$databaseDsn]) {
            $errorChannel = [DbalBackedMessageChannelBuilder::create('failures_async')->withReceiveTimeout(1), PollingMetadata::create('failures_async')->withErrorChannelName(DbalDeadLetterBuilder::STORE_CHANNEL)];
            yield "{$database}, of the application" => [$databaseDsn, [...$errorChannel, ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures_async')]];
            yield "{$database}, of the channel" => [$databaseDsn, [...$errorChannel, PollableChannelConfiguration::createWithDefaults('async')->withErrorChannel('failures_async')]];
        }
    }

    public function test_a_refused_message_of_a_coroutine_channel_that_is_no_longer_registered_is_not_handled(): void
    {
        $extensionObjects = [
            DbalBackedMessageChannelBuilder::create('failures_async')->withReceiveTimeout(1),
            PollingMetadata::create('failures_async')->withErrorChannelName(DbalDeadLetterBuilder::STORE_CHANNEL),
            ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures_async'),
        ];
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'), $extensionObjects);
        $orders->refusals = [2 => PHP_INT_MAX];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));
        [$consumer, $consumed] = $this->bootstrap_orders(
            databaseDsn: (string) getenv('DATABASE_MYSQL'),
            extensionObjects: $extensionObjects,
            channelsOfTheHandler: [SimpleMessageChannelBuilder::createQueueChannel('async'), CoroutineMessageChannelBuilder::create('other')],
        );
        $deadLetter = $consumer->getGateway(DeadLetterGateway::class);

        $consumer->run('failures_async', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $this->assertSame([[], []], [$consumed->notified, $consumed->steps]);
        $this->assertSame(
            ["A message names `async` in its header `ecotone.coroutine_message_channel.not_sent` as the coroutine message channel whose interceptors it still has to pass, but no coroutine message channel of that name is registered, so the message is not handled. Register CoroutineMessageChannelBuilder::create('async') again, or send the message on without that check by naming a target channel at its replay from the dead letter: DeadLetterGateway::replay(\$messageId, targetChannel: '<channel>')."],
            self::failures_of($deadLetter),
        );
        $deadLetter->replay($deadLetter->list(10, 0)[0]->getMessageId(), 'elsewhere');
        $consumer->run('elsewhere', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
        $this->assertSame([[2], 0], [$consumed->notified, $deadLetter->count()]);
    }

    public function test_a_channel_whose_name_holds_a_comma_and_a_percent_sign_is_asked_at_the_replay(): void
    {
        $orders = new class () {
            public bool $refuses = true;
            public array $steps = [];

            #[ChannelInterceptor('a,b%2Cc')]
            public function check(int $order): void
            {
                $this->steps[] = "asked for {$order}";
                if ($this->refuses) {
                    throw new RuntimeException("order {$order} is refused");
                }
            }

            #[Asynchronous('a,b%2Cc')]
            #[CommandHandler('order.notify', endpointId: 'order.notify.endpoint')]
            public function notify(int $order): void
            {
                $this->steps[] = "handled {$order}";
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$orders, DbalConnectionFactory::class => new DbalConnectionFactory((string) getenv('DATABASE_MYSQL'))],
            extensionObjects: [CoroutineMessageChannelBuilder::create('a,b%2Cc'), DbalConfiguration::createWithDefaults(), ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $deadLetter->deleteAll();
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('order.notify', 2));
        $orders->refuses = false;

        $deadLetter->replayAll();

        $this->assertSame([['asked for 2', 'asked for 2', 'handled 2'], 0], [$orders->steps, $deadLetter->count()]);
    }

    public function test_a_refused_message_of_a_tenant_is_kept_in_the_dead_letter_of_that_tenant_and_its_replay_asks_on_the_connection_of_the_tenant(): void
    {
        $tenants = ['a' => new DbalConnectionFactory('sqlite:////tmp/ecotone_coroutine_channel_release_tenant_a.db'), 'b' => new DbalConnectionFactory('sqlite:////tmp/ecotone_coroutine_channel_release_tenant_b.db')];
        foreach ($tenants as $tenant => $factory) {
            $connection = $factory->establishConnection();
            $connection->executeStatement('DROP TABLE IF EXISTS coroutine_channel_released_orders');
            $connection->executeStatement('DROP TABLE IF EXISTS coroutine_channel_released_tenant');
            $connection->executeStatement('CREATE TABLE coroutine_channel_released_orders (id INTEGER)');
            $connection->executeStatement('CREATE TABLE coroutine_channel_released_tenant (name VARCHAR(255))');
            $connection->insert('coroutine_channel_released_tenant', ['name' => $tenant]);
        }
        $orders = new class () {
            public bool $refuses = true;
            public array $askedOn = [];
            public array $notified = [];

            #[CommandHandler('orders.place')]
            public function place(array $orders, #[CurrentConnection] Connection $connection, #[Reference] CommandBus $bus): void
            {
                foreach ($orders as $order) {
                    $connection->insert('coroutine_channel_released_orders', ['id' => $order]);
                    $bus->sendWithRouting('order.notify', $order);
                }
            }

            #[ChannelInterceptor('async')]
            public function check(int $order, #[Reference] MultiTenantConnectionFactory $connections): void
            {
                if ($order === 2) {
                    $this->askedOn[] = $connections->getConnection()->fetchOne('SELECT name FROM coroutine_channel_released_tenant');
                    if ($this->refuses) {
                        throw new RuntimeException("order {$order} is refused");
                    }
                }
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.notify', endpointId: 'order.notify.endpoint')]
            public function notify(int $order): void
            {
                $this->notified[] = $order;
                sort($this->notified);
            }

            #[QueryHandler('failures.count')]
            public function count_failures(#[Reference] DeadLetterGateway $deadLetter): int
            {
                return $deadLetter->count();
            }

            #[CommandHandler('failures.replay')]
            public function replay_failures(#[Reference] DeadLetterGateway $deadLetter): void
            {
                $deadLetter->replayAll();
            }

            #[CommandHandler('failures.delete')]
            public function delete_failures(#[Reference] DeadLetterGateway $deadLetter): void
            {
                $deadLetter->deleteAll();
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$orders, 'tenant_a_connection' => $tenants['a'], 'tenant_b_connection' => $tenants['b']],
            extensionObjects: [
                CoroutineMessageChannelBuilder::create('async'),
                DbalConfiguration::createWithDefaults()->withDeduplication(false),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['a' => 'tenant_a_connection', 'b' => 'tenant_b_connection']),
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $failures = static fn (): array => array_map(static fn (string $tenant): int => $ecotone->sendQueryWithRouting(routingKey: 'failures.count', metadata: ['tenant' => $tenant]), ['a', 'b']);
        foreach (['a', 'b'] as $tenant) {
            $ecotone->sendCommandWithRouting(routingKey: 'failures.delete', metadata: ['tenant' => $tenant]);
        }

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting(routingKey: 'orders.place', command: [1, 2, 3], metadata: ['tenant' => 'a']));
        $this->assertSame([[1, 3], [1, 0]], [$orders->notified, $failures()]);
        $orders->refuses = false;
        $ecotone->sendCommandWithRouting(routingKey: 'failures.replay', metadata: ['tenant' => 'a']);

        $this->assertSame([[1, 2, 3], [0, 0], ['a', 'a']], [$orders->notified, $failures(), $orders->askedOn]);
        $this->assertSame([[1, 2, 3], []], array_map(static fn (DbalConnectionFactory $factory): array => array_map('intval', $factory->establishConnection()->fetchFirstColumn('SELECT id FROM coroutine_channel_released_orders ORDER BY id')), array_values($tenants)));
    }

    #[DataProvider('ways_a_refused_message_is_received_again')]
    public function test_what_an_interceptor_sends_for_a_refused_message_belongs_to_that_message_and_to_its_tenant(?string $asynchronousErrorChannel): void
    {
        $tenants = ['a' => new DbalConnectionFactory('sqlite:////tmp/ecotone_coroutine_channel_release_audit_tenant_a.db'), 'b' => new DbalConnectionFactory('sqlite:////tmp/ecotone_coroutine_channel_release_audit_tenant_b.db')];
        foreach ($tenants as $factory) {
            $connection = $factory->establishConnection();
            $connection->executeStatement('DROP TABLE IF EXISTS coroutine_channel_released_audits');
            $connection->executeStatement('CREATE TABLE coroutine_channel_released_audits (name VARCHAR(255))');
        }
        $orders = new class () {
            public bool $refuses = true;
            public array $headers = [];

            #[CommandHandler('orders.place')]
            public function place(int $order, #[Reference] CommandBus $bus): void
            {
                $bus->sendWithRouting('order.notify', $order);
            }

            #[ChannelInterceptor('async')]
            public function check(int $order, #[Reference] CommandBus $bus): void
            {
                if ($this->refuses) {
                    throw new RuntimeException("order {$order} is refused");
                }
                $bus->sendWithRouting('audit.at_once', $order);
                $bus->sendWithRouting('audit.later', $order);
            }

            #[CommandHandler('audit.at_once')]
            public function audit_at_once(int $order, #[Headers] array $headers, #[CurrentConnection] Connection $connection): void
            {
                $connection->insert('coroutine_channel_released_audits', ['name' => 'at once']);
                $this->headers['at once'] = $headers;
            }

            #[Asynchronous('audits')]
            #[CommandHandler('audit.later', endpointId: 'audit.later.endpoint')]
            public function audit_later(int $order, #[Headers] array $headers, #[CurrentConnection] Connection $connection): void
            {
                $connection->insert('coroutine_channel_released_audits', ['name' => 'later']);
                $this->headers['later'] = $headers;
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.notify', endpointId: 'order.notify.endpoint')]
            public function notify(int $order, #[Headers] array $headers): void
            {
                $this->headers['received'] = $headers;
            }

            #[CommandHandler('failures.replay')]
            public function replay_failures(#[Reference] DeadLetterGateway $deadLetter): void
            {
                $deadLetter->replayAll();
            }

            #[CommandHandler('failures.delete')]
            public function delete_failures(#[Reference] DeadLetterGateway $deadLetter): void
            {
                $deadLetter->deleteAll();
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$orders, 'tenant_a_connection' => $tenants['a'], 'tenant_b_connection' => $tenants['b']],
            extensionObjects: [
                CoroutineMessageChannelBuilder::create('async'),
                DbalBackedMessageChannelBuilder::create('audits')->withReceiveTimeout(1),
                SimpleMessageChannelBuilder::createQueueChannel('failures_async'),
                DbalConfiguration::createWithDefaults()->withDeduplication(false),
                MultiTenantConfiguration::create(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['a' => 'tenant_a_connection', 'b' => 'tenant_b_connection']),
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel($asynchronousErrorChannel ?? DbalDeadLetterBuilder::STORE_CHANNEL),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        foreach (['a', 'b'] as $tenant) {
            $ecotone->sendCommandWithRouting(routingKey: 'failures.delete', metadata: ['tenant' => $tenant]);
        }
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting(routingKey: 'orders.place', command: 2, metadata: ['tenant' => 'b']));
        $orders->refuses = false;

        $asynchronousErrorChannel === null
            ? $ecotone->sendCommandWithRouting(routingKey: 'failures.replay', metadata: ['tenant' => 'b'])
            : $ecotone->run($asynchronousErrorChannel, ExecutionPollingMetadata::createWithTestingSetup());
        foreach (['a', 'b'] as $_) {
            $ecotone->run('audits', ExecutionPollingMetadata::createWithTestingSetup());
        }

        $received = $orders->headers['received'];
        $belongsToTheReceived = ['b', $received[MessageHeaders::MESSAGE_CORRELATION_ID], $received[MessageHeaders::MESSAGE_ID]];
        $belongingOf = static fn (array $headers): array => [$headers['tenant'], $headers[MessageHeaders::MESSAGE_CORRELATION_ID], $headers[MessageHeaders::PARENT_MESSAGE_ID]];
        $this->assertSame([$belongsToTheReceived, $belongsToTheReceived], [$belongingOf($orders->headers['at once']), $belongingOf($orders->headers['later'])]);
        $this->assertSame([[], ['at once', 'later']], array_map(static fn (DbalConnectionFactory $factory): array => $factory->establishConnection()->fetchFirstColumn('SELECT name FROM coroutine_channel_released_audits ORDER BY name'), array_values($tenants)));
    }

    public static function ways_a_refused_message_is_received_again(): iterable
    {
        yield 'replayed from the dead letter' => [null];
        yield 'consumed from an asynchronous error channel' => ['failures_async'];
    }

    public function test_a_refused_message_is_checked_behind_a_queue_whose_header_mapping_does_not_name_its_header(): void
    {
        $extensionObjects = [
            DbalBackedMessageChannelBuilder::create('failures_async')->withReceiveTimeout(1)->withHeaderMapping('routingSlip,contentType,order*'),
            PollingMetadata::create('failures_async')->withErrorChannelName(DbalDeadLetterBuilder::STORE_CHANNEL),
            ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures_async'),
        ];
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'), $extensionObjects);
        $orders->refusals = [2 => PHP_INT_MAX];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));

        $ecotone->run('failures_async', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $this->assertSame([[], 2, ['order 2 is refused']], [$orders->notified, $orders->checked, self::failures_of($ecotone->getGateway(DeadLetterGateway::class))]);
    }

    #[DataProvider('databases')]
    public function test_a_refused_message_its_queue_refuses_too_keeps_the_headers_the_mapping_of_the_queue_leaves_out(string $databaseDsn): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders($databaseDsn, [
            SimpleMessageChannelBuilder::create('failures_async', ChannelRefusingSends::always('failures_async'))->withHeaderMapping('tenant'),
            PollableChannelConfiguration::neverRetry('failures_async')->withErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            PollableChannelConfiguration::createWithDefaults('async')->withErrorChannel('failures_async'),
        ]);
        $orders->refusals = [2 => PHP_INT_MAX];

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting(routingKey: 'order.notify', command: 2, metadata: ['tenant' => 'acme', 'note' => 'urgent']));

        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->assertSame([[], ['Broker refused the message']], [$orders->notified, self::failures_of($deadLetter)]);
        $headers = $deadLetter->show($deadLetter->list(10, 0)[0]->getMessageId())->getHeaders();
        $this->assertSame(['acme', 'urgent', 'async'], [$headers->get('tenant'), $headers->get('note'), $headers->get('ecotone.coroutine_message_channel.not_sent')]);
    }

    public function test_a_message_a_coroutine_error_channel_refuses_at_once_is_logged_as_lost(): void
    {
        [$ecotone, $orders, , $logger] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'), [
            CoroutineMessageChannelBuilder::create('failures_async'),
            ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('failures_async'),
        ]);
        $orders->refusals = [2 => PHP_INT_MAX];
        $orders->refusesFailures = true;

        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [1, 2]));

        $this->assertSame([[1], [RuntimeException::class], 0], [$orders->notified, $logger->lost, $ecotone->getGateway(DeadLetterGateway::class)->count()]);
    }

    public function test_a_message_two_coroutine_channels_refused_passes_the_interceptors_of_both_before_it_is_handled(): void
    {
        [$ecotone, $orders] = $this->orders_refused_by_two_coroutine_channels('failures_async');
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->assertSame([[], ['failure 2 is refused']], [$orders->notified, self::failures_of($deadLetter)]);
        [$orders->refusals, $orders->refusesFailures, $orders->steps] = [[], false, []];

        $deadLetter->replayAll();

        $this->assertSame([['5 of 2', '1 of 2', '-1 of 2', 'failure 2', 'handled 2'], [false], 0], [$orders->steps, $orders->headerSeen, $deadLetter->count()]);
    }

    public function test_the_handler_of_a_coroutine_error_channel_that_refused_the_message_is_asked_for_that_channel_only(): void
    {
        [$ecotone, $orders] = $this->orders_refused_by_two_coroutine_channels('failures.asynchronous');
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $this->assertSame([[], ['failure 2 is refused']], [$orders->failuresHandled, self::failures_of($deadLetter)]);
        [$orders->refusesFailures, $orders->steps] = [false, []];

        $deadLetter->replayAll();

        $this->assertSame([['failure 2'], [[2, 'async']], [], 0], [$orders->steps, $orders->failuresHandled, $orders->notified, $deadLetter->count()]);
    }

    private function orders_refused_by_two_coroutine_channels(string $errorChannelOfTheHandler): array
    {
        [$ecotone, $orders] = $bootstrapped = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'), [
            CoroutineMessageChannelBuilder::create('failures_async'),
            PollableChannelConfiguration::createWithDefaults('async')->withErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            PollableChannelConfiguration::createWithDefaults('failures_async')->withErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel($errorChannelOfTheHandler),
        ]);
        $orders->refusals = [2 => PHP_INT_MAX];
        $orders->refusesFailures = true;
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('failures.replay'));

        return $bootstrapped;
    }

    public function test_a_replay_refused_again_fails_and_keeps_the_dead_letter_when_the_coroutine_channel_is_its_own_error_channel(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'), [
            PollableChannelConfiguration::createWithDefaults('async')->withErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
            ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel('async'),
        ]);
        $orders->refusals = [2 => PHP_INT_MAX];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $code = null;

        try {
            CoroutineTesting::runAtOnce(static fn () => $deadLetter->replayAll());
        } catch (Throwable $exception) {
            $code = $exception->getCode();
        }

        $this->assertSame([MessagingErrorCode::CoroutineChannelIsItsOwnErrorChannel->value, [], 2, ['order 2 is refused']], [$code, $orders->notified, $orders->checked, self::failures_of($deadLetter)]);
    }

    public function test_a_replay_refused_again_fails_and_keeps_the_dead_letter_when_no_error_channel_is_set_for_the_handler(): void
    {
        [$ecotone, $orders] = $this->bootstrap_orders((string) getenv('DATABASE_MYSQL'), [
            PollableChannelConfiguration::createWithDefaults('async')->withErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
        ]);
        $orders->refusals = [2 => PHP_INT_MAX];
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting('orders.place', [2]));
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $failure = null;

        try {
            $deadLetter->replayAll();
        } catch (Throwable $exception) {
            $failure = $exception->getMessage();
        }

        $this->assertSame(['order 2 is refused', [], 2, ['order 2 is refused']], [$failure, $orders->notified, $orders->checked, self::failures_of($deadLetter)]);
    }

    private function recorder_failing_for_the_channel(): SpanRecorder
    {
        return new class () implements SpanRecorder {
            public bool $fails = false;

            public function record(Span $span): void
            {
                if ($this->fails && $span->name === 'send async') {
                    throw new RuntimeException('recording failed');
                }
            }
        };
    }

    public static function databases(): iterable
    {
        yield 'mysql' => [(string) getenv('DATABASE_MYSQL')];
        yield 'mariadb' => [(string) getenv('DATABASE_MARIADB')];
        if (extension_loaded('swoole')) {
            yield 'postgresql' => [(string) (str_starts_with((string) getenv('DATABASE_DSN'), 'pgsql') ? getenv('DATABASE_DSN') : getenv('SECONDARY_DATABASE_DSN'))];
        }
    }

    private static function failures_of(DeadLetterGateway $deadLetter): array
    {
        return array_map(static fn (ErrorContext $failed): string => $failed->getMessage(), $deadLetter->list(10, 0));
    }

    private function bootstrap_orders(string $databaseDsn, ?array $extensionObjects = null, ?SpanRecorder $recorder = null, bool $checkedAtTheCommit = false, ?array $channelsOfTheHandler = null): array
    {
        $factory = new DbalConnectionFactory($databaseDsn);
        $connection = $factory->establishConnection();
        $connection->executeStatement('DROP TABLE IF EXISTS coroutine_channel_released_orders');
        $connection->executeStatement('CREATE TABLE coroutine_channel_released_orders (id INTEGER' . ($checkedAtTheCommit ? ', UNIQUE (id) DEFERRABLE INITIALLY DEFERRED' : '') . ')');
        $logger = new class () extends AbstractLogger {
            public array $lost = [];
            public array $handledAnyway = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if (str_contains((string) $message, 'lost a message')) {
                    $this->lost[] = $context['exception_class'];
                }
                if (str_contains((string) $message, 'took a message and handles it')) {
                    $this->handledAnyway[] = $context['exception_class'];
                }
            }
        };
        $orders = new class () {
            public array $refusals = [];
            public int $attempts = 0;
            public int $checked = 0;
            public array $notified = [];
            public array $consumedFailures = [];
            public array $steps = [];
            public array $headerSeen = [];
            public bool $refusesFailures = false;
            public array $failuresHandled = [];
            public array $refusalsBehindTheSendRetries = [];
            public bool $failHandling = false;

            #[CommandHandler('orders.place')]
            public function place(array $orders, #[CurrentConnection] Connection $connection, #[Reference] CommandBus $bus): string
            {
                $this->attempts++;
                foreach ($orders as $order) {
                    $connection->insert('coroutine_channel_released_orders', ['id' => $order]);
                    $bus->sendWithRouting('order.notify', $order);
                }

                return 'placed ' . implode(', ', $orders);
            }

            #[InternalHandler('orders.place.gateway')]
            public function place_through_gateway(array $orders, #[CurrentConnection] Connection $connection, #[Reference] CommandBus $bus): string
            {
                return $this->place(orders: $orders, connection: $connection, bus: $bus);
            }

            #[ConsoleCommand('orders.place.console')]
            public function place_console(int $first, #[CurrentConnection] Connection $connection, #[Reference] CommandBus $bus): void
            {
                $this->place(orders: range($first, $first + 2), connection: $connection, bus: $bus);
            }

            #[Asynchronous('orders', asynchronousExecution: [new DelayedRetry(initialDelayInMilliseconds: 1, maxRetries: 1, deadLetterChannel: 'consumed_failures')])]
            #[CommandHandler('orders.place.async', endpointId: 'orders.place.async.endpoint')]
            public function place_asynchronously(array $orders, #[CurrentConnection] Connection $connection, #[Reference] CommandBus $bus): void
            {
                $this->place(orders: $orders, connection: $connection, bus: $bus);
            }

            #[InternalHandler('consumed_failures')]
            public function consumed_failure(array $orders): void
            {
                $this->consumedFailures[] = $orders;
            }

            #[ChannelInterceptor('failures_async')]
            public function check_failure(int $order): void
            {
                $this->steps[] = "failure {$order}";
                if ($this->refusesFailures) {
                    throw new RuntimeException("failure {$order} is refused");
                }
            }

            #[Asynchronous('failures_async')]
            #[InternalHandler('failures.asynchronous', endpointId: 'failures.asynchronous.endpoint')]
            public function handle_failure(int $order, #[Header('ecotone.coroutine_message_channel.not_sent')] ?string $refusedBy): void
            {
                $this->failuresHandled[] = [$order, $refusedBy];
            }

            #[CommandHandler('failures.replay')]
            public function replay_failures(#[Reference] DeadLetterGateway $deadLetter): void
            {
                $deadLetter->replayAll();
            }

            #[ChannelInterceptor('async', precedence: 5)]
            public function check_before(int $order): void
            {
                $this->steps[] = "5 of {$order}";
            }

            #[ChannelInterceptor('async', precedence: -1)]
            public function check_behind_the_send_retries(int $order): void
            {
                $this->steps[] = "-1 of {$order}";
                if (in_array(needle: $order, haystack: $this->refusalsBehindTheSendRetries, strict: true)) {
                    throw new RuntimeException("order {$order} is refused");
                }
            }

            #[ChannelInterceptor('async')]
            public function check(int $order): void
            {
                $this->checked++;
                $this->steps[] = "1 of {$order}";
                if (($this->refusals[$order] ?? 0) > 0) {
                    $this->refusals[$order]--;
                    throw new RuntimeException("order {$order} is refused");
                }
            }

            #[Asynchronous('async')]
            #[CommandHandler('order.notify', endpointId: 'order.notify.endpoint')]
            public function notify(int $order, #[Headers] array $headers): void
            {
                $this->headerSeen[] = array_key_exists('ecotone.coroutine_message_channel.not_sent', $headers);
                if ($this->failHandling) {
                    throw new RuntimeException("notifying about {$order} failed");
                }
                $this->steps[] = "handled {$order}";
                $this->notified[] = $order;
                sort($this->notified);
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [ReleasedOrdersGateway::class],
            containerOrAvailableServices: [$orders, 'logger' => $logger, DbalConnectionFactory::class => $factory, ...($recorder === null ? [] : ['failing_recorder' => $recorder])],
            extensionObjects: [
                ...($channelsOfTheHandler ?? [CoroutineMessageChannelBuilder::create('async')]),
                DbalBackedMessageChannelBuilder::create('orders')->withReceiveTimeout(1),
                SimpleMessageChannelBuilder::createQueueChannel('elsewhere'),
                DbalConfiguration::createWithDefaults(),
                ...($extensionObjects ?? [ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL)]),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->getGateway(DeadLetterGateway::class)->deleteAll();

        return [$ecotone, $orders, static fn (): array => array_map('intval', $factory->establishConnection()->fetchFirstColumn('SELECT id FROM coroutine_channel_released_orders ORDER BY id')), $logger];
    }
}

interface ReleasedOrdersGateway
{
    #[DbalTransaction]
    #[MessageGateway('orders.place.gateway')]
    public function place(array $orders): string;
}
