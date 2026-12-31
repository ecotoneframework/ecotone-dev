<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\PDO\MySQL\Driver as MySQLDriver;
use Doctrine\DBAL\Driver\PDO\PgSQL\Driver as PgSQLDriver;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver as SQLiteDriver;
use Doctrine\DBAL\Driver\Statement;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Scheduling\Duration;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * licence Apache-2.0
 * @internal
 */
final class ExpiredMessageOnDbalChannelTest extends DbalMessagingTestCase
{
    private const EXPIRING = [MessageHeaders::TIME_TO_LIVE => 1000];

    public static function positionsOfExpiredMessages(): iterable
    {
        yield 'one in front of valid ones' => [['expired', 'valid-1', 'valid-2', 'valid-3']];
        yield 'several in a row in front of valid ones' => [['expired', 'expired', 'expired', 'valid-1', 'valid-2', 'valid-3']];
        yield 'one between valid ones' => [['valid-1', 'expired', 'valid-2', 'valid-3']];
        yield 'one before each valid one' => [['expired', 'valid-1', 'expired', 'valid-2', 'expired', 'valid-3']];
        yield 'one behind valid ones' => [['valid-1', 'valid-2', 'valid-3', 'expired']];
    }

    #[DataProvider('positionsOfExpiredMessages')]
    public function test_one_run_handles_every_valid_message_and_no_expired_one(array $sent): void
    {
        $ecotone = $this->bootstrap();
        $this->send($ecotone, $sent);

        $ecotone->advanceTimeBy(Duration::seconds(1));
        $this->consume($ecotone);

        $this->assertSame(['valid-1', 'valid-2', 'valid-3'], $this->handledBy($ecotone));
    }

    public function test_one_run_reaches_a_valid_message_behind_more_expired_ones_than_it_could_take_one_by_one(): void
    {
        $sender = $this->bootstrap();
        $this->send($sender, [...array_fill(0, 50, 'expired'), 'valid-1']);
        $consumer = $this->bootstrap('2026-03-01 12:00:01', beforeStatement: function () use (&$consumer): void {
            $consumer->advanceTimeBy(Duration::milliseconds(10));
        });

        $this->consume($consumer);

        $this->assertSame(['valid-1'], $this->handledBy($consumer));
    }

    public function test_an_expired_message_is_not_delivered_after_the_redelivery_time(): void
    {
        $ecotone = $this->bootstrap();
        $this->send($ecotone, ['expired', 'valid-1']);

        $ecotone->advanceTimeBy(Duration::seconds(1));
        $this->consume($ecotone);
        $ecotone->advanceTimeBy(Duration::minutes(21));
        $this->consume($ecotone);

        $this->assertSame(['valid-1'], $this->handledBy($ecotone));
    }

    public function test_acknowledging_a_message_removes_no_other_message(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommandWithRouting('order.place', 'valid-of-default-priority');
        $ecotone->sendCommandWithRouting('order.place', 'expired', metadata: [...self::EXPIRING, MessageHeaders::PRIORITY => 5]);
        $ecotone->sendCommandWithRouting('order.place', 'valid-of-higher-priority', metadata: [MessageHeaders::PRIORITY => 3]);

        $ecotone->advanceTimeBy(Duration::seconds(1));
        $this->consume($ecotone);
        $ecotone->advanceTimeBy(Duration::minutes(21));
        $this->consume($ecotone);

        $this->assertSame(['valid-of-higher-priority', 'valid-of-default-priority'], $this->handledBy($ecotone));
    }

    public static function strategiesPuttingAFailedMessageBack(): iterable
    {
        yield 'resend' => [FinalFailureStrategy::RESEND];
        yield 'release' => [FinalFailureStrategy::RELEASE];
    }

    #[DataProvider('strategiesPuttingAFailedMessageBack')]
    public function test_rejecting_a_failed_message_removes_no_other_message(FinalFailureStrategy $finalFailureStrategy): void
    {
        $failures = 0;
        $ecotone = $this->bootstrap(
            whileHandling: function () use (&$failures): void {
                if ($failures++ === 0) {
                    throw new RuntimeException('the order was refused');
                }
            },
            finalFailureStrategy: $finalFailureStrategy,
        );
        $ecotone->sendCommandWithRouting('order.place', 'valid-of-default-priority');
        $ecotone->sendCommandWithRouting('order.place', 'expired', metadata: [...self::EXPIRING, MessageHeaders::PRIORITY => 5]);
        $ecotone->sendCommandWithRouting('order.place', 'valid-of-higher-priority', metadata: [MessageHeaders::PRIORITY => 3]);

        $ecotone->advanceTimeBy(Duration::seconds(1));
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages(stopOnError: false));
        $ecotone->advanceTimeBy(Duration::minutes(21));
        $this->consume($ecotone);

        $handled = $this->handledBy($ecotone);
        sort($handled);
        $this->assertSame(['valid-of-default-priority', 'valid-of-higher-priority'], $handled);
        $this->assertSame(3, $failures);
    }

    public function test_a_message_whose_time_to_live_has_not_ended_is_handled_behind_an_expired_one(): void
    {
        $ecotone = $this->bootstrap();
        $this->send($ecotone, ['expired']);
        $ecotone->sendCommandWithRouting('order.place', 'ends-in-the-next-second', metadata: [MessageHeaders::TIME_TO_LIVE => 2000]);
        $ecotone->sendCommandWithRouting('order.place', 'ends-later', metadata: [MessageHeaders::TIME_TO_LIVE => 60000]);

        $ecotone->advanceTimeBy(Duration::seconds(1));
        $this->consume($ecotone);

        $this->assertSame(['ends-in-the-next-second', 'ends-later'], $this->handledBy($ecotone));
    }

    public function test_an_expired_message_removes_no_valid_message_of_another_channel(): void
    {
        $ecotone = $this->bootstrap();
        $this->send($ecotone, ['expired', 'valid-1']);
        $ecotone->sendCommandWithRouting('invoice.issue', 'expired', metadata: self::EXPIRING);
        $ecotone->sendCommandWithRouting('invoice.issue', 'ends-in-the-next-second', metadata: [MessageHeaders::TIME_TO_LIVE => 2000]);
        $ecotone->sendCommandWithRouting('invoice.issue', 'without-time-to-live');

        $ecotone->advanceTimeBy(Duration::seconds(1));
        $this->consume($ecotone);
        $ecotone->run('invoices', ExecutionPollingMetadata::createWithFinishWhenNoMessages());

        $this->assertSame(['valid-1'], $this->handledBy($ecotone));
        $this->assertSame(['ends-in-the-next-second', 'without-time-to-live'], $ecotone->sendQueryWithRouting('invoice.issued'));
    }

    public function test_a_late_acknowledgement_does_not_remove_the_message_delivered_again_to_another_consumer(): void
    {
        $sender = $this->bootstrap();
        $this->send($sender, ['expired', 'valid-1']);
        $second = $this->bootstrap('2026-03-01 12:21:01', beforeStatement: $this->stopOnceAMessageWasHandled());
        $first = $this->bootstrap('2026-03-01 12:00:01', whileHandling: fn () => $this->consumeUntilStopped($second));
        $third = $this->bootstrap('2026-03-01 12:43:00');

        $this->consume($first);
        $this->consume($third);

        $this->assertSame([['valid-1'], ['valid-1'], ['valid-1']], [$this->handledBy($first), $this->handledBy($second), $this->handledBy($third)]);
    }

    public function test_a_delayed_message_behind_an_expired_one_is_handled_once_it_is_due(): void
    {
        $ecotone = $this->bootstrap();
        $this->send($ecotone, ['expired']);
        $ecotone->sendCommandWithRouting('order.place', 'delayed', metadata: [MessageHeaders::DELIVERY_DELAY => 5000]);
        $this->send($ecotone, ['valid-1']);

        $ecotone->advanceTimeBy(Duration::seconds(1));
        $this->consume($ecotone);
        $this->assertSame(['valid-1'], $this->handledBy($ecotone));

        $ecotone->advanceTimeBy(Duration::seconds(4));
        $this->consume($ecotone);
        $this->assertSame(['valid-1', 'delayed'], $this->handledBy($ecotone));
    }

    public function test_an_expired_message_of_higher_priority_does_not_hide_the_valid_ones(): void
    {
        $ecotone = $this->bootstrap();
        $this->send($ecotone, ['valid-1']);
        $ecotone->sendCommandWithRouting('order.place', 'urgent', metadata: [MessageHeaders::PRIORITY => 5]);
        $ecotone->sendCommandWithRouting('order.place', 'expired', metadata: [...self::EXPIRING, MessageHeaders::PRIORITY => 9]);
        $this->send($ecotone, ['valid-2']);

        $ecotone->advanceTimeBy(Duration::seconds(1));
        $this->consume($ecotone);

        $this->assertSame(['urgent', 'valid-1', 'valid-2'], $this->handledBy($ecotone));
    }

    public function test_a_message_that_expired_while_its_consumer_was_stopped_is_delivered_again(): void
    {
        $sender = $this->bootstrap();
        $this->send($sender, ['expired']);
        $stopped = $this->bootstrap(beforeStatement: $this->stopOnceAMessageWasHandled());
        $next = $this->bootstrap('2026-03-01 12:21:00');

        $this->consumeUntilStopped($stopped);
        $this->consume($next);

        $this->assertSame([['expired'], ['expired']], [$this->handledBy($stopped), $this->handledBy($next)]);
    }

    public static function statementsOfAConsumer(): iterable
    {
        foreach (range(1, 14) as $statement) {
            yield "before statement {$statement}" => [$statement];
        }
    }

    #[DataProvider('statementsOfAConsumer')]
    public function test_two_consumers_at_once_handle_every_valid_message_once(int $statementAnotherConsumerRunsBefore): void
    {
        $sender = $this->bootstrap();
        $this->send($sender, ['expired', 'valid-1', 'expired', 'valid-2', 'valid-3']);
        $another = $this->bootstrap('2026-03-01 12:00:01');
        $consumer = $this->bootstrap('2026-03-01 12:00:01', beforeStatement: function (int $statement) use ($another, $statementAnotherConsumerRunsBefore): void {
            if ($statement === $statementAnotherConsumerRunsBefore) {
                $this->consume($another);
            }
        });

        $this->consume($consumer);

        $handled = [...$this->handledBy($consumer), ...$this->handledBy($another)];
        sort($handled);
        $this->assertSame(['valid-1', 'valid-2', 'valid-3'], $handled);
    }

    public static function statementsBeforeAMessageIsHandled(): iterable
    {
        foreach (range(1, 9) as $statement) {
            yield "before statement {$statement}" => [$statement];
        }
    }

    #[DataProvider('statementsBeforeAMessageIsHandled')]
    public function test_no_valid_message_is_lost_or_delivered_twice_when_a_consumer_stops_while_it_receives(int $statementTheConsumerStopsBefore): void
    {
        $sender = $this->bootstrap();
        $this->send($sender, ['expired', 'valid-1', 'valid-2']);
        $stopped = $this->bootstrap('2026-03-01 12:00:01', beforeStatement: function (int $statement) use ($statementTheConsumerStopsBefore): void {
            if ($statement >= $statementTheConsumerStopsBefore) {
                throw new RuntimeException('the consumer stopped');
            }
        });
        $next = $this->bootstrap('2026-03-01 12:00:01');

        $this->consumeUntilStopped($stopped);
        $this->consume($next);
        $next->advanceTimeBy(Duration::minutes(21));
        $this->consume($next);

        $this->assertSame([], $this->handledBy($stopped));
        $validHandled = array_values(array_diff($this->handledBy($next), ['expired']));
        sort($validHandled);
        $this->assertSame(['valid-1', 'valid-2'], $validHandled);
    }

    private function stopOnceAMessageWasHandled(): Closure
    {
        return static function (int $statement, array $handled): void {
            if ($handled !== []) {
                throw new RuntimeException('the consumer stopped');
            }
        };
    }

    private function send(FlowTestSupport $ecotone, array $orders): void
    {
        foreach ($orders as $order) {
            $ecotone->sendCommandWithRouting('order.place', $order, metadata: $order === 'expired' ? self::EXPIRING : []);
        }
    }

    private function consume(FlowTestSupport $ecotone): void
    {
        $ecotone->run('orders', ExecutionPollingMetadata::createWithFinishWhenNoMessages());
    }

    private function consumeUntilStopped(FlowTestSupport $ecotone): void
    {
        try {
            $this->consume($ecotone);
        } catch (RuntimeException $exception) {
            $this->assertSame('the consumer stopped', $exception->getMessage());

            return;
        }

        $this->fail('The consumer did not stop');
    }

    private function handledBy(FlowTestSupport $ecotone): array
    {
        return $ecotone->sendQueryWithRouting('order.placed');
    }

    private function bootstrap(string $time = '2026-03-01 12:00:00', ?Closure $beforeStatement = null, ?Closure $whileHandling = null, FinalFailureStrategy $finalFailureStrategy = FinalFailureStrategy::RESEND): FlowTestSupport
    {
        $orders = new class ($whileHandling) {
            private array $placed = [];
            private array $issued = [];

            public function __construct(private ?Closure $whileHandling)
            {
            }

            #[Asynchronous('orders')]
            #[CommandHandler('order.place', endpointId: 'order.place.endpoint')]
            public function place(string $order): void
            {
                if ($this->whileHandling !== null) {
                    ($this->whileHandling)();
                }
                $this->placed[] = $order;
            }

            #[Asynchronous('invoices')]
            #[CommandHandler('invoice.issue', endpointId: 'invoice.issue.endpoint')]
            public function issue(string $invoice): void
            {
                $this->issued[] = $invoice;
            }

            #[QueryHandler('invoice.issued')]
            public function issued(): array
            {
                return $this->issued;
            }

            #[QueryHandler('order.placed')]
            public function placed(): array
            {
                return $this->placed;
            }
        };

        return $this->bootstrapFlowTesting(
            classesToResolve: [$orders::class],
            containerOrAvailableServices: [$orders, DbalConnectionFactory::class => $this->connectionFactoryCalling($beforeStatement === null ? null : static fn (int $statement) => $beforeStatement($statement, $orders->placed()))],
            extensionObjects: [
                DbalBackedMessageChannelBuilder::create('orders')->withFinalFailureStrategy($finalFailureStrategy),
                DbalBackedMessageChannelBuilder::create('invoices'),
                DbalConfiguration::createWithDefaults()->withDeduplication(false),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            testConfiguration: TestConfiguration::createWithDefaults()
                ->withTimeAt(new DateTimeImmutable($time))
                ->withDatabaseTablesSetUpOnBootstrap($beforeStatement === null),
        );
    }

    private function connectionFactoryCalling(?Closure $beforeStatement): DbalConnectionFactory
    {
        if ($beforeStatement === null) {
            return new DbalConnectionFactory(self::databaseDsn());
        }
        $driver = new class () extends AbstractDriverMiddleware {
            public function __construct()
            {
                $dsn = (string) getenv('DATABASE_DSN');
                parent::__construct(match (true) {
                    str_starts_with($dsn, 'mysql') => new MySQLDriver(),
                    str_starts_with($dsn, 'sqlite') => new SQLiteDriver(),
                    default => new PgSQLDriver(),
                });
            }

            public function connect(array $params): DriverConnection
            {
                return new class (parent::connect($params), $params['beforeStatement']) extends AbstractConnectionMiddleware {
                    private int $statement = 0;

                    public function __construct(DriverConnection $connection, private Closure $beforeStatement)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        ($this->beforeStatement)(++$this->statement);

                        return parent::prepare($sql);
                    }
                };
            }
        };

        return new DbalConnectionFactory(['dsn' => self::databaseDsn(), 'connection' => ['driverClass' => $driver::class, 'beforeStatement' => $beforeStatement]]);
    }
}
