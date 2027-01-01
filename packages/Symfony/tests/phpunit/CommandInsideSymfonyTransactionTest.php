<?php

declare(strict_types=1);

namespace Test;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\Persistence\AbstractManagerRegistry;
use Doctrine\Persistence\Proxy;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Deduplicated;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\TransactionReconnectProtectionMiddleware;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Symfony\SymfonyConnectionReference;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

/**
 * licence Apache-2.0
 * @internal
 */
final class CommandInsideSymfonyTransactionTest extends TestCase
{
    private Connection $connection;
    private string $commandId;

    protected function setUp(): void
    {
        $this->connection = $this->openConnection();
        $this->connection->executeStatement('DROP TABLE IF EXISTS symfony_transaction_orders');
        $this->connection->executeStatement('CREATE TABLE symfony_transaction_orders (failure VARCHAR(255))');
        $this->commandId = Uuid::v7()->toRfc4122();
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public static function commands(): iterable
    {
        foreach (['order.store', 'order.store.deduplicated'] as $routingKey) {
            yield $routingKey . ' on a Doctrine DBAL connection' => [$routingKey, SymfonyConnectionReference::defaultConnection('default')];
            yield $routingKey . ' on a Doctrine manager registry' => [$routingKey, SymfonyConnectionReference::defaultManagerRegistry('default')];
        }
    }

    #[DataProvider('commands')]
    public function test_a_command_failing_inside_a_doctrine_transaction_is_attempted_once_and_handled_when_sent_again(string $routingKey, SymfonyConnectionReference $connectionReference): void
    {
        $ecotone = $this->bootstrap($connectionReference);

        $failure = $this->connection->transactional(fn () => $this->failureOf($ecotone, $routingKey));
        $attemptsInsideTransaction = $ecotone->sendQueryWithRouting('order.attempts');
        $failureWhenSentAgain = $this->failureOf($ecotone, $routingKey);

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $attemptsInsideTransaction);
        self::assertNull($failureWhenSentAgain);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    #[DataProvider('commands')]
    public function test_a_command_outside_of_a_doctrine_transaction_is_retried(string $routingKey, SymfonyConnectionReference $connectionReference): void
    {
        $ecotone = $this->bootstrap($connectionReference);

        $failure = $this->failureOf($ecotone, $routingKey);

        self::assertNull($failure);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
        self::assertSame(['fails once'], $this->connection->fetchFirstColumn('SELECT failure FROM symfony_transaction_orders'));
    }

    public static function connectionsBesideTheDefaultOne(): iterable
    {
        yield 'Doctrine DBAL connection' => [SymfonyConnectionReference::createForConnection('beside', 'beside')];
        yield 'Doctrine manager registry' => [SymfonyConnectionReference::createForManagerRegistry('beside', referenceName: 'beside')];
    }

    #[DataProvider('connectionsBesideTheDefaultOne')]
    public function test_a_command_is_not_retried_inside_a_transaction_on_a_symfony_connection_registered_beside_the_default_one(SymfonyConnectionReference $besideTheDefaultOne): void
    {
        $connection = $this->openConnection();
        $ecotone = $this->bootstrap(SymfonyConnectionReference::defaultConnection('default'), connections: ['beside' => $connection], connectionReferences: [$besideTheDefaultOne]);

        $failure = $connection->transactional(fn () => $this->failureOf($ecotone, 'order.store'));
        $connection->close();

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    public static function connectionsThatAreNotConfigured(): iterable
    {
        yield 'Doctrine DBAL connection' => [SymfonyConnectionReference::createForConnection('other', 'other')];
        yield 'Doctrine manager registry' => [SymfonyConnectionReference::createForManagerRegistry('other', referenceName: 'other')];
    }

    #[DataProvider('connectionsThatAreNotConfigured')]
    public function test_a_registered_symfony_connection_that_is_not_configured_does_not_stop_commands_that_do_not_use_it(SymfonyConnectionReference $notConfigured): void
    {
        $ecotone = $this->bootstrap(SymfonyConnectionReference::defaultConnection('default'), connectionReferences: [$notConfigured]);

        $failure = $this->failureOf($ecotone, 'order.store');

        self::assertNull($failure);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    #[DataProvider('connectionsThatAreNotConfigured')]
    public function test_a_command_is_not_retried_inside_a_doctrine_transaction_beside_a_registered_connection_that_is_not_configured(SymfonyConnectionReference $notConfigured): void
    {
        $ecotone = $this->bootstrap(SymfonyConnectionReference::defaultConnection('default'), connectionReferences: [$notConfigured]);

        $failure = $this->connection->transactional(fn () => $this->failureOf($ecotone, 'order.store'));

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    private function openConnection(): Connection
    {
        return DriverManager::getConnection(
            (new DsnParser(['pgsql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql', 'sqlite' => 'pdo_sqlite']))->parse(getenv('DATABASE_DSN') ?: 'pgsql://ecotone:secret@localhost:5432/ecotone'),
            (new Configuration())->setMiddlewares([new TransactionReconnectProtectionMiddleware()]),
        );
    }

    private function failureOf(FlowTestSupport $ecotone, string $routingKey): ?string
    {
        try {
            $ecotone->sendCommandWithRouting($routingKey, 'fails once', metadata: [MessageHeaders::MESSAGE_ID => $this->commandId]);
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    private function bootstrap(SymfonyConnectionReference $connectionReference, array $connections = [], array $connectionReferences = []): FlowTestSupport
    {
        $doctrine = new class (['default' => $this->connection, ...$connections]) extends AbstractManagerRegistry {
            public function __construct(private array $openConnections)
            {
                parent::__construct(name: 'ORM', connections: array_combine(array_keys($openConnections), array_keys($openConnections)), managers: [], defaultConnection: 'default', defaultManager: '', proxyInterfaceName: Proxy::class);
            }

            protected function getService(string $name): object
            {
                return $this->openConnections[$name];
            }

            protected function resetService(string $name): void
            {
            }
        };
        $handlers = new class () {
            private int $attempts = 0;

            #[CommandHandler('order.store', endpointId: 'order.store.endpoint')]
            public function store(string $failure, #[CurrentConnection] Connection $connection): void
            {
                $connection->insert('symfony_transaction_orders', ['failure' => $failure]);
                if (++$this->attempts === 1 || $failure === 'always fails') {
                    throw new RuntimeException('the order failed');
                }
            }

            #[Deduplicated]
            #[CommandHandler('order.store.deduplicated', endpointId: 'order.store.deduplicated.endpoint')]
            public function storeDeduplicated(string $failure, #[CurrentConnection] Connection $connection): void
            {
                $this->store($failure, $connection);
            }

            #[QueryHandler('order.attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }
        };

        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$handlers, 'doctrine' => $doctrine],
            extensionObjects: [$connectionReference, ...$connectionReferences],
            enabledModules: [ModulePackageList::SYMFONY_PACKAGE, ModulePackageList::DBAL_PACKAGE],
        );
    }
}
