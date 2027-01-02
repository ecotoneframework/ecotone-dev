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
use PHPUnit\Framework\Attributes\TestWith;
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

    #[TestWith(['DATABASE_MYSQL'])]
    #[TestWith(['DATABASE_MARIADB'])]
    public function test_a_deadlock_cannot_undo_a_payment_recorded_by_another_consumer_in_the_same_millisecond(string $dsnVariable): void
    {
        $dsn = $this->dsnFrom($dsnVariable);
        $payments = $this->paymentTableOn($dsn);
        $anotherConsumer = $this->consumer(connection: $dsn, consumerName: 'another consumer', initialTime: self::NOW);
        $firstConsumer = $this->consumer(connection: $dsn, consumerName: 'first consumer', initialTime: self::NOW, afterStoring: function (Connection $connection) use ($anotherConsumer): void {
            $connection->executeStatement('ROLLBACK');
            $this->pay($anotherConsumer);

            throw new DeadlockException(new class (message: 'Deadlock found when trying to get lock', sqlState: '40001', code: 1213) extends AbstractException {
            }, null);
        });

        $this->pay($firstConsumer);

        self::assertSame(['another consumer'], $payments->fetchFirstColumn('SELECT consumer FROM deadlock_payments'));
        self::assertSame(1, $firstConsumer->sendQueryWithRouting('payment.attempts'));
        self::assertSame(1, $anotherConsumer->sendQueryWithRouting('payment.attempts'));
    }

    #[TestWith(['DATABASE_MYSQL', self::NOW])]
    #[TestWith(['DATABASE_MYSQL', self::A_MINUTE_LATER])]
    #[TestWith(['DATABASE_MARIADB', self::NOW])]
    #[TestWith(['DATABASE_MARIADB', self::A_MINUTE_LATER])]
    public function test_a_message_another_consumer_handled_after_the_server_ended_the_transaction_of_the_first_one_is_handled_once(string $dsnVariable, string $otherTime): void
    {
        $dsn = $this->dsnFrom($dsnVariable);
        $setUp = $this->paymentTableOn($dsn);
        $anotherConsumer = $this->consumer(connection: $dsn, consumerName: 'another consumer', initialTime: $otherTime);
        $firstConsumer = $this->consumer(connection: $dsn, consumerName: 'first consumer', initialTime: self::NOW, afterStoring: function (Connection $connection) use ($anotherConsumer): void {
            $connection->executeStatement('ROLLBACK');
            $this->pay($anotherConsumer);

            throw new RuntimeException('the payment failed');
        });

        $this->pay($firstConsumer);

        self::assertSame(['another consumer'], $setUp->fetchFirstColumn('SELECT consumer FROM deadlock_payments'));
        self::assertSame(1, $firstConsumer->sendQueryWithRouting('payment.attempts'));
    }

    public function test_rolling_back_only_the_handlers_savepoint_preserves_the_payment_and_skips_a_resend(): void
    {
        $dsn = $this->dsnFrom('DATABASE_DSN');
        if (! str_starts_with($dsn, 'pgsql')) {
            $this->markTestSkipped('MySQL and MariaDB end the whole transaction on a deadlock, and SQLite knows none: only PostgreSQL can continue from a savepoint');
        }
        $connectionFactory = new DbalConnectionFactory($dsn);
        $payments = $this->paymentTableOn($dsn);
        $consumer = $this->consumer(connection: $connectionFactory, consumerName: 'first consumer', initialTime: self::NOW, afterStoring: static function (Connection $connection): void {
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

        self::assertSame(1, $consumer->sendQueryWithRouting('payment.attempts'));
        self::assertSame(['first consumer'], $payments->fetchFirstColumn('SELECT consumer FROM deadlock_payments'));
    }

    private function dsnFrom(string $dsnVariable): string
    {
        $dsn = getenv($dsnVariable);
        if (! is_string($dsn) || $dsn === '') {
            $this->markTestSkipped("{$dsnVariable} names no database");
        }

        return $dsn;
    }

    private function paymentTableOn(string $dsn): Connection
    {
        $connection = (new DbalConnectionFactory($dsn))->createContext()->getDbalConnection();
        $connection->executeStatement('DROP TABLE IF EXISTS deadlock_payments');
        $connection->executeStatement('CREATE TABLE deadlock_payments (consumer VARCHAR(50))');

        return $connection;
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
