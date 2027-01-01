<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Recoverability;

use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\ChannelInterceptor;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\PartitionDeadLetter;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ErrorCode\DeadLetterErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\CoroutineMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\PollableChannelConfiguration;
use Ecotone\Api\ExtensionObject\PollingMetadata;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\ErrorContext;
use Ecotone\Test\CoroutineTesting;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresMethod;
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
final class PartitionDeadLetterCoroutineChannelTest extends TestCase
{
    private object $orders;

    #[DataProvider('databases')]
    public function test_a_queued_replay_keeps_the_failed_message_until_its_handler_succeeds(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn, isQueue: true);
        $this->orders->failing = [1];
        $this->send($ecotone, [1, 2]);
        $this->orders->failing = [];
        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();

        self::assertSame([1 => 1, 2 => 2], $this->held($ecotone));
        $this->consumeQueue($ecotone);
        self::assertSame([[1, 2], []], [$this->orders->handled, $this->held($ecotone)]);
    }

    #[DataProvider('channels')]
    public function test_when_sending_the_next_message_fails_the_handled_message_stays_removed_and_replay_can_resume(?string $databaseDsn, bool $isQueue): void
    {
        $logger = new class () extends AbstractLogger {
            public array $errors = [];

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->errors[] = (string) $message;
                }
            }
        };
        $ecotone = $this->bootstrap(databaseDsn: $databaseDsn, isQueue: $isQueue, services: ['logger' => $logger]);
        $this->orders->failing = [1];
        $this->send($ecotone, [1, 2, 3]);
        $this->orders->failing = [];
        $this->orders->refused = [2];
        $this->orders->refusedReplays = [2];
        $logger->errors = [];
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $deadLetter->replayAll();
        $this->consumeQueue($ecotone);

        self::assertSame([[1], [2 => 2, 3 => 3]], [$this->orders->handled, $this->held($ecotone)]);
        self::assertStringContainsString('ecotone:deadletter:replay', implode(' ', $logger->errors));

        $this->orders->refused = [];
        $this->orders->refusedReplays = [];
        $deadLetter->replayAll();
        $this->consumeQueue($ecotone);
        self::assertSame([[1, 2, 3], []], [$this->orders->handled, $this->held($ecotone)]);
    }

    #[DataProvider('channels')]
    public function test_a_replay_of_two_held_messages_of_one_key_handles_each_once_and_in_order(?string $databaseDsn, bool $isQueue): void
    {
        $ecotone = $this->bootstrap($databaseDsn, $isQueue);
        $this->orders->failing = [1];
        $this->send($ecotone, [1, 2]);
        $this->assertSame([[], [1 => 1, 2 => 2]], [$this->orders->handled, $this->held($ecotone)]);
        $this->orders->failing = [];

        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $this->consumeQueue($ecotone);

        $this->assertSame([[1, 2], 0], [$this->orders->handled, $ecotone->getGateway(DeadLetterGateway::class)->count()]);
    }

    #[DataProvider('ways_to_replay')]
    public function test_every_way_to_replay_handles_two_held_messages_of_one_key_once_and_in_order(?string $databaseDsn, bool $inACoroutine, bool $byConsoleCommand): void
    {
        $ecotone = $this->bootstrap($databaseDsn);
        $this->orders->failing = [1];
        $this->send($ecotone, [1, 2]);
        $this->orders->failing = [];
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $messageId = $deadLetter->list(10, 0)[0]->getMessageId();
        $replay = static fn () => $byConsoleCommand
            ? $ecotone->runConsoleCommand('ecotone:deadletter:replay', ['messageId' => $messageId])
            : $deadLetter->replay($messageId);

        $inACoroutine ? CoroutineTesting::runAtOnce($replay) : $replay();

        $this->assertSame([[1, 2], 0], [$this->orders->handled, $deadLetter->count()]);
    }

    public static function ways_to_replay(): iterable
    {
        foreach (self::databases() as $database => [$databaseDsn]) {
            yield "{$database}, gateway in a plain process" => [$databaseDsn, false, false];
            yield "{$database}, gateway inside a coroutine" => [$databaseDsn, true, false];
            yield "{$database}, console command in a plain process" => [$databaseDsn, false, true];
            yield "{$database}, console command inside a coroutine" => [$databaseDsn, true, true];
        }
    }

    #[DataProvider('channels')]
    public function test_a_replay_stops_at_the_held_message_that_fails_again_and_the_next_replay_goes_on_from_it(?string $databaseDsn, bool $isQueue): void
    {
        $ecotone = $this->bootstrap($databaseDsn, $isQueue);
        $this->orders->failing = [1];
        $this->send($ecotone, [1, 2, 3]);
        $this->orders->failing = [2];

        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $this->consumeQueue($ecotone);
        $this->assertSame([[1], [2, 3]], [$this->orders->handled, array_values($this->held($ecotone))]);
        self::assertContains('order 2 failed', $this->failures($ecotone));
        $this->orders->failing = [];
        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $this->consumeQueue($ecotone);

        $this->assertSame([[1, 2, 3], 0], [$this->orders->handled, $ecotone->getGateway(DeadLetterGateway::class)->count()]);
    }

    #[DataProvider('channels')]
    public function test_a_message_held_for_another_key_stays_held_when_a_key_is_replayed(?string $databaseDsn, bool $isQueue): void
    {
        $ecotone = $this->bootstrap($databaseDsn, $isQueue);
        $this->orders->failing = [1, 3];
        $this->send($ecotone, [1, 2]);
        $this->send(ecotone: $ecotone, orders: [3, 4], key: 'other');
        $this->orders->failing = [];
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $ofFirstKey = array_values(array_filter($deadLetter->list(10, 0), static fn (ErrorContext $failed): bool => $failed->partitionKey === 'first'));

        $deadLetter->replay($ofFirstKey[0]->getMessageId());
        $this->consumeQueue($ecotone);

        $this->assertSame([[1, 2], [1 => 3, 2 => 4]], [$this->orders->handled, $this->held($ecotone)]);
    }

    #[DataProvider('databases')]
    public function test_a_refused_message_refused_again_at_its_replay_is_handled_once_when_it_passes(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn);
        $this->orders->refused = [1];
        $this->send($ecotone, [1]);
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);

        $deadLetter->replayAll();
        $this->assertSame([[], ['order 1 is refused']], [$this->orders->handled, $this->failures($ecotone)]);
        $this->orders->refused = [];
        $deadLetter->replayAll();

        $this->assertSame([[1], 0], [$this->orders->handled, $deadLetter->count()]);
    }

    #[DataProvider('databases')]
    public function test_messages_of_the_key_of_a_refused_message_wait_behind_it_and_are_handled_in_order_by_its_replay(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn);
        $this->orders->refused = [1];

        $this->send($ecotone, [1, 2, 3]);
        $this->send(ecotone: $ecotone, orders: [4], key: 'other');

        $this->assertSame([[4], [1 => 1, 2 => 2, 3 => 3]], [$this->orders->handled, $this->held($ecotone)]);
        $this->orders->refused = [];
        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $this->assertSame([[4, 1, 2, 3], 0], [$this->orders->handled, $ecotone->getGateway(DeadLetterGateway::class)->count()]);
    }

    #[DataProvider('databases')]
    public function test_a_refused_message_refused_again_at_its_replay_stays_in_front_of_the_messages_of_its_key(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn);
        $this->orders->refused = [1];
        $this->send($ecotone, [1, 2]);
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);

        $deadLetter->replayAll();

        $this->assertSame([[], [1, 2]], [$this->orders->handled, array_values($this->held($ecotone))]);
        $this->orders->refused = [];
        $deadLetter->replayAll();
        $this->assertSame([[1, 2], 0], [$this->orders->handled, $deadLetter->count()]);
    }

    #[DataProvider('databases')]
    public function test_a_refused_message_on_an_asynchronous_error_channel_holds_its_key_once_it_reaches_the_dead_letter(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap(databaseDsn: $databaseDsn, extensionObjects: [
            SimpleMessageChannelBuilder::createQueueChannel('failures'),
            PollingMetadata::create('failures')->withErrorChannelName(DbalDeadLetterBuilder::STORE_CHANNEL),
            PollableChannelConfiguration::createWithDefaults('orders')->withErrorChannel('failures'),
        ]);
        $consumeFailures = static fn () => $ecotone->run('failures', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $this->orders->refused = [1];
        $this->send($ecotone, [1]);
        $this->assertSame([], $this->held($ecotone));

        $consumeFailures();
        $this->send($ecotone, [2, 3]);

        $this->assertSame([[], [1 => 1, 2 => 2, 3 => 3]], [$this->orders->handled, $this->held($ecotone)]);
        $this->orders->refused = [];
        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $consumeFailures();
        $this->assertSame([[1, 2, 3], 0], [$this->orders->handled, $ecotone->getGateway(DeadLetterGateway::class)->count()]);
    }

    #[DataProvider('databases')]
    public function test_a_message_refused_after_an_asynchronous_sender_with_a_key_of_its_own_is_held_under_the_key_of_its_own_handler(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn);
        $this->orders->refused = [1];
        $sendAsynchronously = static function (array $orders) use ($ecotone): void {
            $ecotone->sendCommandWithRouting(routingKey: 'orders.place.async', command: $orders, metadata: ['key' => 'first', 'customer' => 'sender']);
            CoroutineTesting::runAtOnce(static fn () => $ecotone->run('placing', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false)));
        };

        $sendAsynchronously([1, 2]);
        $sendAsynchronously([3]);

        $failed = $ecotone->getGateway(DeadLetterGateway::class)->list(10, 0);
        $this->assertSame([2, [], [1 => 1, 2 => 2, 3 => 3]], [$this->orders->placed, $this->orders->handled, $this->held($ecotone)]);
        $this->assertSame([['notifying', 'first']], array_values(array_unique(array_map(static fn (ErrorContext $failed): array => [$failed->partitionTrackingName, $failed->partitionKey], $failed), SORT_REGULAR)));
    }

    #[DataProvider('databases')]
    public function test_a_refused_message_of_a_handler_that_holds_no_key_takes_none_from_its_asynchronous_sender(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn);
        $this->orders->refused = [1];
        $ecotone->sendCommandWithRouting(routingKey: 'orders.mail.async', command: [1, 2], metadata: ['customer' => 'sender']);

        CoroutineTesting::runAtOnce(static fn () => $ecotone->run('placing', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false)));

        $failed = $ecotone->getGateway(DeadLetterGateway::class)->list(10, 0);
        $this->assertSame([['order 1 is refused'], null, [2]], [$this->failures($ecotone), $failed[0]->partitionKey, $this->orders->handled]);
    }

    #[DataProvider('databases')]
    public function test_an_asynchronous_handler_that_fails_after_it_replayed_a_message_of_a_coroutine_channel_is_held_under_its_own_key(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn);
        $this->orders->failing = [1];
        $this->send($ecotone, [1]);
        $this->orders->failing = [];
        $ecotone->sendCommandWithRouting(routingKey: 'orders.replay.async', metadata: ['customer' => 'sender']);

        $ecotone->run('placing', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));

        $held = array_filter($ecotone->getGateway(DeadLetterGateway::class)->list(10, 0), static fn (ErrorContext $failed): bool => $failed->getMessage() === 'replaying failed afterwards');
        $this->assertSame([['placing', 'sender']], array_values(array_map(static fn (ErrorContext $failed): array => [$failed->partitionTrackingName, $failed->partitionKey], $held)));
    }

    #[DataProvider('databases')]
    public function test_a_dead_letter_of_another_handler_of_the_event_stays_when_it_fails_while_the_replayed_message_waits_on_a_queue(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn, isQueue: true);
        $this->orders->failing = [1];
        $this->orders->failingMails = [1];
        $ecotone->publishEventWithRouting(routingKey: 'order.placed', event: 1, metadata: ['key' => 'first']);
        $this->consumeQueue($ecotone);
        $this->orders->failing = [];

        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $this->consumeMails($ecotone);
        $this->consumeQueue($ecotone);

        $this->assertSame([[1], ['mail of order 1 failed']], [$this->orders->handled, $this->failures($ecotone)]);
    }

    #[DataProvider('databases')]
    public function test_a_dead_letter_of_another_handler_of_the_event_stays_when_both_are_replayed_and_it_fails_again_first(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn, isQueue: true);
        $this->orders->failing = [1];
        $this->orders->failingMails = [1];
        $ecotone->publishEventWithRouting(routingKey: 'order.placed', event: 1, metadata: ['key' => 'first']);
        $this->consumeQueue($ecotone);
        $this->consumeMails($ecotone);
        $this->orders->failing = [];

        $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $this->consumeMails($ecotone);
        $this->consumeQueue($ecotone);

        $this->assertSame([[1], ['mail of order 1 failed']], [$this->orders->handled, $this->failures($ecotone)]);
    }

    #[DataProvider('databases')]
    public function test_a_dead_letter_of_another_handler_of_the_event_stays_when_it_fails_during_the_replay_of_a_key_on_a_coroutine_channel(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn);
        $this->orders->failing = [1];
        $this->orders->failingMails = [1];
        CoroutineTesting::runAtOnce(static function () use ($ecotone): void {
            $ecotone->publishEventWithRouting(routingKey: 'order.placed', event: 1, metadata: ['key' => 'first']);
            $ecotone->publishEventWithRouting(routingKey: 'order.placed', event: 2, metadata: ['key' => 'first']);
        });
        $this->orders->failing = [];
        $firstWasHandled = new Coroutine\Channel(1);
        $mailsWereConsumed = new Coroutine\Channel(1);
        $this->orders->beforeHandling[2] = static function () use ($firstWasHandled, $mailsWereConsumed): void {
            $firstWasHandled->push(true);
            $mailsWereConsumed->pop(5);
        };

        CoroutineTesting::runAtOnce(
            static fn () => $ecotone->getGateway(DeadLetterGateway::class)->replayAll(),
            function () use ($ecotone, $firstWasHandled, $mailsWereConsumed): void {
                $firstWasHandled->pop(5);
                $this->consumeMails($ecotone);
                $mailsWereConsumed->push(true);
            },
        );

        $this->assertSame([[1, 2], ['mail of order 1 failed']], [$this->orders->handled, $this->failures($ecotone)]);
    }

    #[DataProvider('databases')]
    public function test_a_message_arriving_while_its_key_is_replayed_is_handled_behind_the_held_ones(?string $databaseDsn): void
    {
        $followed = new Coroutine\Channel(3);
        $logger = new class ($followed) extends AbstractLogger {
            public function __construct(private Coroutine\Channel $followed)
            {
            }

            public function log($level, Stringable|string $message, array $context = []): void
            {
                if (str_contains((string) $message, 'into the dead letter without being handled')) {
                    $this->followed->push(true);
                }
            }
        };
        $ecotone = $this->bootstrap(databaseDsn: $databaseDsn, services: ['logger' => $logger]);
        $this->orders->failing = [1];
        $this->send($ecotone, [1, 2]);
        $this->orders->failing = [];
        $replayStarted = new Coroutine\Channel(1);
        $arrived = null;
        $this->orders->beforeHandling[1] = static function () use ($followed, $replayStarted, &$arrived): void {
            $followed->pop(5);
            $replayStarted->push(true);
            $arrived = $followed->pop(5);
        };

        CoroutineTesting::runAtOnce(
            static fn () => $ecotone->getGateway(DeadLetterGateway::class)->replayAll(),
            static function () use ($ecotone, $replayStarted): void {
                $replayStarted->pop(5);
                $ecotone->sendCommandWithRouting(routingKey: 'orders.place', command: [3], metadata: ['key' => 'first']);
            },
        );

        $this->assertSame([true, [1, 2, 3], 0], [$arrived, $this->orders->handled, $ecotone->getGateway(DeadLetterGateway::class)->count()]);
    }

    public static function lateDeliveries(): iterable
    {
        foreach (self::databases() as $database => [$databaseDsn]) {
            yield "{$database}, late failure" => [$databaseDsn, true];
            yield "{$database}, late success" => [$databaseDsn, false];
        }
    }

    #[DataProvider('lateDeliveries')]
    public function test_a_late_replay_cannot_restore_the_entry_or_release_the_next_message_twice(?string $databaseDsn, bool $fails): void
    {
        $ecotone = $this->bootstrap(databaseDsn: $databaseDsn, deduplication: false);
        $this->orders->failing = [1];
        $this->send($ecotone, [1, 2]);
        $this->orders->failing = [];
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $started = new Coroutine\Channel(1);
        $completed = new Coroutine\Channel(1);
        $this->orders->beforeHandling[1] = function () use ($started, $completed, $fails): void {
            unset($this->orders->beforeHandling[1]);
            $started->push(true);
            $completed->pop(5);
            $this->orders->failing = $fails ? [1] : [];
        };

        CoroutineTesting::runAtOnce(
            static fn () => $deadLetter->replayAll(),
            static function () use ($started, $completed, $deadLetter): void {
                $started->pop(5);
                $deadLetter->replayAll();
                $completed->push(true);
            },
        );

        self::assertSame($fails ? [1, 2] : [1, 2, 1], $this->orders->handled);
        self::assertSame(0, $deadLetter->count());
    }

    #[DataProvider('databases')]
    public function test_two_replays_of_one_key_at_once_lose_no_held_message_and_the_next_replay_leaves_none_behind(?string $databaseDsn): void
    {
        $ecotone = $this->bootstrap($databaseDsn);
        $this->orders->failing = [1];
        $this->send($ecotone, [1, 2, 3]);
        $this->orders->failing = [];
        $this->orders->beforeHandling[1] = static fn (): mixed => (new Coroutine\Channel(1))->pop(0.01);
        $replay = static fn () => $ecotone->getGateway(DeadLetterGateway::class)->replayAll();
        $replayBesideAnother = static function () use ($replay): void {
            try {
                $replay();
            } catch (Throwable $failure) {
                if ($failure->getCode() !== DeadLetterErrorCode::DeadLetterMessageNotFound->value) {
                    throw $failure;
                }
            }
        };

        CoroutineTesting::runAtOnce($replayBesideAnother, $replayBesideAnother);
        $replay();

        $this->assertSame([[1, 2, 3], 0], [array_values(array_unique($this->orders->handled)), $ecotone->getGateway(DeadLetterGateway::class)->count()]);
    }

    public static function channels(): iterable
    {
        foreach (self::databases() as $database => [$databaseDsn]) {
            yield "{$database}, coroutine channel" => [$databaseDsn, false];
            yield "{$database}, queue" => [$databaseDsn, true];
        }
    }

    public static function databases(): iterable
    {
        yield 'in memory' => [null];
        yield 'mysql' => [(string) getenv('DATABASE_MYSQL')];
        yield 'mariadb' => [(string) getenv('DATABASE_MARIADB')];
        if (extension_loaded('swoole')) {
            yield 'postgresql' => [(string) (str_starts_with((string) getenv('DATABASE_DSN'), 'pgsql') ? getenv('DATABASE_DSN') : getenv('SECONDARY_DATABASE_DSN'))];
        }
    }

    private function send(FlowTestSupport $ecotone, array $orders, string $key = 'first'): void
    {
        CoroutineTesting::runAtOnce(static fn () => $ecotone->sendCommandWithRouting(routingKey: 'orders.place', command: $orders, metadata: ['key' => $key]));
        $this->consumeQueue($ecotone);
    }

    private function consumeQueue(FlowTestSupport $ecotone): void
    {
        if ($this->orders->isQueue) {
            $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        }
    }

    private function consumeMails(FlowTestSupport $ecotone): void
    {
        $ecotone->run('mailing', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
    }

    private function failures(FlowTestSupport $ecotone): array
    {
        return array_map(static fn (ErrorContext $failed): string => $failed->getMessage(), $ecotone->getGateway(DeadLetterGateway::class)->list(10, 0));
    }

    private function held(FlowTestSupport $ecotone): array
    {
        $deadLetter = $ecotone->getGateway(DeadLetterGateway::class);
        $held = [];
        foreach ($deadLetter->list(10, 0) as $failed) {
            if ($failed->partitionKey !== null) {
                $held[$failed->partitionPosition] = (int) $deadLetter->show($failed->getMessageId())->getHeaders()->get('order');
            }
        }
        ksort($held);

        return $held;
    }

    private function bootstrap(?string $databaseDsn, bool $isQueue = false, array $extensionObjects = [], array $services = [], bool $deduplication = true): FlowTestSupport
    {
        $this->orders = new class ($isQueue) {
            public array $failing = [];
            public array $failingMails = [];
            public array $beforeHandling = [];
            public array $refused = [];
            public array $refusedReplays = [];
            public array $handled = [];
            public int $placed = 0;

            public function __construct(public readonly bool $isQueue)
            {
            }

            #[CommandHandler('orders.place')]
            public function place(array $orders, #[Reference] CommandBus $bus): void
            {
                foreach ($orders as $order) {
                    $bus->sendWithRouting(routingKey: 'order.notify', command: $order, metadata: ['order' => $order]);
                }
            }

            #[PartitionDeadLetter(partitionHeaderName: 'customer', trackingName: 'placing')]
            #[Asynchronous('placing')]
            #[CommandHandler('orders.place.async', endpointId: 'orders.place.async.endpoint')]
            public function place_asynchronously(array $orders, #[Reference] CommandBus $bus): void
            {
                $this->placed++;
                $this->place(orders: $orders, bus: $bus);
            }

            #[PartitionDeadLetter(partitionHeaderName: 'customer', trackingName: 'placing')]
            #[Asynchronous('placing')]
            #[CommandHandler('orders.mail.async', endpointId: 'orders.mail.async.endpoint')]
            public function mail_asynchronously(array $orders, #[Reference] CommandBus $bus): void
            {
                foreach ($orders as $order) {
                    $bus->sendWithRouting('order.mail', $order);
                }
            }

            #[PartitionDeadLetter(partitionHeaderName: 'customer', trackingName: 'placing')]
            #[Asynchronous('placing')]
            #[CommandHandler('orders.replay.async', endpointId: 'orders.replay.async.endpoint')]
            public function replay_asynchronously(#[Reference] DeadLetterGateway $deadLetter): void
            {
                $deadLetter->replayAll();

                throw new RuntimeException('replaying failed afterwards');
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.mail', endpointId: 'order.mail.endpoint')]
            public function mail(int $order): void
            {
                $this->handled[] = $order;
            }

            #[ChannelInterceptor('*orders')]
            public function checkReplay(int $order): void
            {
                if (in_array(needle: $order, haystack: $this->refusedReplays, strict: true)) {
                    throw new RuntimeException("replay of order {$order} is refused");
                }
            }

            #[ChannelInterceptor('orders')]
            public function check(int $order): void
            {
                if (in_array(needle: $order, haystack: $this->refused, strict: true)) {
                    throw new RuntimeException("order {$order} is refused");
                }
            }

            #[PartitionDeadLetter(partitionHeaderName: 'key', trackingName: 'notifying')]
            #[Asynchronous('orders')]
            #[CommandHandler('order.notify', endpointId: 'order.notify.endpoint')]
            public function notify(int $order): void
            {
                if (isset($this->beforeHandling[$order])) {
                    ($this->beforeHandling[$order])();
                }
                if (in_array(needle: $order, haystack: $this->failing, strict: true)) {
                    throw new RuntimeException("order {$order} failed");
                }
                $this->handled[] = $order;
            }

            #[PartitionDeadLetter(partitionHeaderName: 'key', trackingName: 'confirming')]
            #[Asynchronous('orders')]
            #[EventHandler('order.placed', endpointId: 'order.placed.confirm.endpoint')]
            public function confirm(int $order): void
            {
                $this->notify($order);
            }

            #[Asynchronous('mailing')]
            #[EventHandler('order.placed', endpointId: 'order.placed.mail.endpoint')]
            public function mail_the_customer(int $order): void
            {
                if (in_array(needle: $order, haystack: $this->failingMails, strict: true)) {
                    throw new RuntimeException("mail of order {$order} failed");
                }
            }
        };
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$this->orders, ...$services, ...($databaseDsn === null ? [] : [DbalConnectionFactory::class => new DbalConnectionFactory($databaseDsn)])],
            extensionObjects: [
                $isQueue ? SimpleMessageChannelBuilder::createQueueChannel('orders') : CoroutineMessageChannelBuilder::create('orders')->withCoroutines(1),
                SimpleMessageChannelBuilder::createQueueChannel('placing'),
                SimpleMessageChannelBuilder::createQueueChannel('mailing'),
                DbalConfiguration::createWithDefaults()->withDeduplication($deduplication),
                ServiceConfiguration::createWithDefaults()->withDefaultErrorChannel(DbalDeadLetterBuilder::STORE_CHANNEL),
                ...$extensionObjects,
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $ecotone->getGateway(DeadLetterGateway::class)->deleteAll();

        return $ecotone;
    }
}
