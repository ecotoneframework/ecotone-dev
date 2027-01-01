<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Deduplication;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Deduplicated;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

/**
 * licence Apache-2.0
 * @internal
 */
final class DeduplicationAfterTheDatabaseEndedTheTransactionTest extends TestCase
{
    private const NOW = '2026-01-01 12:00:00';
    private const A_MINUTE_LATER = '2026-01-01 12:01:00';

    private string $paymentId;

    protected function setUp(): void
    {
        $this->paymentId = Uuid::v7()->toRfc4122();
    }

    public static function enginesEndingTheTransactionOnDeadlock(): iterable
    {
        yield 'mysql' => ['DATABASE_MYSQL'];
        yield 'mariadb' => ['DATABASE_MARIADB'];
    }

    #[DataProvider('enginesEndingTheTransactionOnDeadlock')]
    #[RequiresPhpExtension('pcntl')]
    #[RequiresPhpExtension('posix')]
    public function test_a_message_another_consumer_handled_after_a_deadlock_of_the_first_one_at_the_same_moment_is_handled_once(string $dsnVariable): void
    {
        $dsn = $this->dsnFrom($dsnVariable);
        $setUp = $this->paymentTablesOn($dsn);
        $anotherConsumer = $this->consumer($dsn, consumerName: 'another consumer', initialTime: self::NOW);
        $deadlocked = false;
        $firstConsumer = $this->consumer($dsn, consumerName: 'first consumer', initialTime: self::NOW, afterStoring: function (Connection $connection) use ($dsn, $anotherConsumer, &$deadlocked): void {
            try {
                $this->deadlockWithAnotherProcess($connection, $dsn);
            } catch (DeadlockException $deadlock) {
                $deadlocked = true;
                $this->pay($anotherConsumer);

                throw $deadlock;
            }
        });

        $this->pay($firstConsumer);

        self::assertTrue($deadlocked);
        self::assertSame(['another consumer'], $setUp->fetchFirstColumn('SELECT consumer FROM deadlock_payments'));
        self::assertSame(1, $firstConsumer->sendQueryWithRouting('payment.attempts'));
    }

    #[DataProvider('enginesEndingTheTransactionOnDeadlock')]
    public function test_a_message_another_consumer_handled_after_the_server_ended_the_transaction_of_the_first_one_is_handled_once(string $dsnVariable): void
    {
        $dsn = $this->dsnFrom($dsnVariable);
        $setUp = $this->paymentTablesOn($dsn);
        $anotherConsumer = $this->consumer($dsn, consumerName: 'another consumer', initialTime: self::A_MINUTE_LATER);
        $firstConsumer = $this->consumer($dsn, consumerName: 'first consumer', initialTime: self::NOW, afterStoring: function (Connection $connection) use ($anotherConsumer): void {
            $connection->executeStatement('ROLLBACK');
            $this->pay($anotherConsumer);

            throw new RuntimeException('the payment failed');
        });

        $this->pay($firstConsumer);

        self::assertSame(['another consumer'], $setUp->fetchFirstColumn('SELECT consumer FROM deadlock_payments'));
        self::assertSame(1, $firstConsumer->sendQueryWithRouting('payment.attempts'));
    }

    public function test_a_message_whose_deadlock_was_rolled_back_to_a_savepoint_of_the_handler_is_handled_when_sent_again(): void
    {
        $dsn = $this->dsnFrom('DATABASE_DSN');
        if (! str_starts_with($dsn, 'pgsql')) {
            $this->markTestSkipped('MySQL and MariaDB end the whole transaction on a deadlock, and SQLite knows none: only PostgreSQL can continue from a savepoint');
        }
        $connectionFactory = new DbalConnectionFactory($dsn);
        $this->paymentTablesOn($dsn);
        $consumer = $this->consumer($connectionFactory, consumerName: 'first consumer', initialTime: self::NOW, afterStoring: static function (Connection $connection): void {
            $connection->transactional(static fn () => throw new DeadlockException(new class ('deadlock detected', '40P01') extends AbstractException {
            }, null));
        });

        $connectionFactory->createContext()->getDbalConnection()->transactional(function () use ($consumer): void {
            try {
                $this->pay($consumer);
            } catch (DeadlockException) {
            }
        });
        $this->pay($consumer);

        self::assertSame(2, $consumer->sendQueryWithRouting('payment.attempts'));
    }

    private function dsnFrom(string $dsnVariable): string
    {
        $dsn = getenv($dsnVariable);
        if (! is_string($dsn) || $dsn === '') {
            $this->markTestSkipped("{$dsnVariable} names no database");
        }

        return $dsn;
    }

    private function paymentTablesOn(string $dsn): Connection
    {
        $connection = (new DbalConnectionFactory($dsn))->createContext()->getDbalConnection();
        foreach (['deadlock_payments', 'deadlock_accounts', 'deadlock_entries'] as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
        $connection->executeStatement('CREATE TABLE deadlock_payments (consumer VARCHAR(50))');
        $connection->executeStatement('CREATE TABLE deadlock_accounts (id INT PRIMARY KEY, balance INT)');
        $connection->executeStatement('CREATE TABLE deadlock_entries (amount INT)');
        $connection->executeStatement('INSERT INTO deadlock_accounts VALUES (1, 0), (2, 0)');

        return $connection;
    }

    private function deadlockWithAnotherProcess(Connection $connection, string $dsn): void
    {
        $connection->executeStatement('UPDATE deadlock_accounts SET balance = 1 WHERE id = 1');
        [$ready, $signal] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        $process = pcntl_fork();
        if ($process === 0) {
            $this->holdTheSecondAccountAndAskForTheFirst($dsn, $signal);
        }
        fclose($signal);

        try {
            fgets($ready);
            $connection->executeStatement('UPDATE deadlock_accounts SET balance = 1 WHERE id = 2');
        } finally {
            pcntl_waitpid($process, $status);
        }
    }

    /**
     * @param resource $signal
     */
    private function holdTheSecondAccountAndAskForTheFirst(string $dsn, $signal): never
    {
        try {
            $connection = (new DbalConnectionFactory($dsn))->createContext()->getDbalConnection();
            $connection->beginTransaction();
            $connection->executeStatement('INSERT INTO deadlock_entries VALUES ' . implode(', ', array_fill(0, 500, '(1)')));
            $connection->executeStatement('UPDATE deadlock_accounts SET balance = 2 WHERE id = 2');
            fwrite($signal, "ready\n");
            $connection->executeStatement('UPDATE deadlock_accounts SET balance = 2 WHERE id = 1');
            $connection->commit();
        } finally {
            posix_kill(posix_getpid(), SIGKILL);
        }
        exit(1);
    }

    private function pay(FlowTestSupport $consumer): void
    {
        $consumer->sendCommandWithRouting('payment.pay', metadata: [MessageHeaders::MESSAGE_ID => $this->paymentId]);
    }

    private function consumer(string|DbalConnectionFactory $connection, string $consumerName, string $initialTime, ?Closure $afterStoring = null): FlowTestSupport
    {
        $handler = new class ($consumerName, $afterStoring) {
            private int $attempts = 0;

            public function __construct(private readonly string $consumerName, private readonly ?Closure $afterStoring)
            {
            }

            #[Deduplicated]
            #[CommandHandler('payment.pay', endpointId: 'payment.pay.endpoint')]
            public function pay(#[CurrentConnection] Connection $connection): void
            {
                $connection->insert('deadlock_payments', ['consumer' => $this->consumerName]);
                if (++$this->attempts === 1 && $this->afterStoring !== null) {
                    ($this->afterStoring)($connection);
                }
            }

            #[QueryHandler('payment.attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => $connection instanceof DbalConnectionFactory ? $connection : new DbalConnectionFactory($connection)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            initialTime: new DateTimeImmutable($initialTime),
        );
    }
}
