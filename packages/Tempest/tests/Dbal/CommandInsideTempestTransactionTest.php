<?php

declare(strict_types=1);

namespace Test\Ecotone\Tempest\Dbal;

use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Deduplicated;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Api\Tempest\TempestConnectionReference;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Tempest\Container\GenericContainer;
use Tempest\Database\Config\DatabaseConfig;
use Tempest\Database\Connection\Connection;
use Tempest\Database\Connection\PDOConnection;
use Tempest\Database\Transactions\GenericTransactionManager;
use Test\Ecotone\Tempest\TempestDatabaseConfigFactory;

/**
 * licence Apache-2.0
 * @internal
 */
final class CommandInsideTempestTransactionTest extends TestCase
{
    private const CONFIG_TAG = 'transactional';

    private string $commandId;

    protected function setUp(): void
    {
        $this->commandId = Uuid::v7()->toRfc4122();
    }

    protected function tearDown(): void
    {
        GenericContainer::setInstance(null);
    }

    #[TestWith(['order.store', null])]
    #[TestWith(['order.store', self::CONFIG_TAG])]
    #[TestWith(['order.store.deduplicated', null])]
    #[TestWith(['order.store.deduplicated', self::CONFIG_TAG])]
    #[TestWith(['order.store.deduplicated.without.transaction', null])]
    #[TestWith(['order.store.deduplicated.without.transaction', self::CONFIG_TAG])]
    public function test_resending_after_catching_the_failure_inside_a_tempest_transaction(string $routingKey, ?string $tag): void
    {
        $tempestConnection = $this->registerTempestConnection($tag);
        $ecotone = $this->bootstrap($this->connectionReference($tag), $tempestConnection);
        $transactionManager = new GenericTransactionManager($tempestConnection);

        $transactionManager->begin();
        $failure = $this->failureOf($ecotone, $routingKey);
        $attemptsInsideTransaction = $ecotone->sendQueryWithRouting('order.attempts');
        $failureWhenSentAgain = $this->failureOf($ecotone, $routingKey);
        $transactionManager->commit();

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $attemptsInsideTransaction);
        self::assertNull($failureWhenSentAgain);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
        $orders = $tempestConnection->prepare('SELECT COUNT(*) FROM tempest_transaction_orders');
        $orders->execute();
        self::assertSame(2, (int) $orders->fetchColumn());
    }

    #[TestWith(['order.store', null])]
    #[TestWith(['order.store', self::CONFIG_TAG])]
    #[TestWith(['order.store.deduplicated', null])]
    #[TestWith(['order.store.deduplicated', self::CONFIG_TAG])]
    #[TestWith(['order.store.deduplicated.without.transaction', null])]
    #[TestWith(['order.store.deduplicated.without.transaction', self::CONFIG_TAG])]
    public function test_resending_after_rolling_back_a_tempest_transaction_stores_one_order(string $routingKey, ?string $tag): void
    {
        $tempestConnection = $this->registerTempestConnection($tag);
        $ecotone = $this->bootstrap($this->connectionReference($tag), $tempestConnection);
        $transactionManager = new GenericTransactionManager($tempestConnection);

        $transactionManager->begin();
        self::assertSame('the order failed', $this->failureOf($ecotone, $routingKey));
        $transactionManager->rollback();
        $failure = $this->failureOf($ecotone, $routingKey);

        self::assertNull($failure);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
        $orders = $tempestConnection->prepare('SELECT COUNT(*) FROM tempest_transaction_orders');
        $orders->execute();
        self::assertSame(1, (int) $orders->fetchColumn());
    }

    #[TestWith(['order.store', null])]
    #[TestWith(['order.store', self::CONFIG_TAG])]
    #[TestWith(['order.store.deduplicated', null])]
    #[TestWith(['order.store.deduplicated', self::CONFIG_TAG])]
    #[TestWith(['order.store.deduplicated.without.transaction', null])]
    #[TestWith(['order.store.deduplicated.without.transaction', self::CONFIG_TAG])]
    public function test_a_command_after_a_tempest_transaction_ended_is_retried(string $routingKey, ?string $tag): void
    {
        $tempestConnection = $this->registerTempestConnection($tag);
        $ecotone = $this->bootstrap($this->connectionReference($tag), $tempestConnection);
        $transactionManager = new GenericTransactionManager($tempestConnection);

        $transactionManager->begin();
        $transactionManager->commit();
        $failure = $this->failureOf($ecotone, $routingKey);

        self::assertNull($failure);
        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_a_tempest_connection_registered_beside_the_default_one(): void
    {
        $tempestConnection = $this->registerTempestConnection(self::CONFIG_TAG);
        $transactionManager = new GenericTransactionManager($this->openTempestConnection('beside'));
        $ecotone = $this->bootstrap(
            connectionReference: TempestConnectionReference::create(self::CONFIG_TAG, DbalConnectionFactory::class),
            tempestConnection: $tempestConnection,
            connectionReferences: [TempestConnectionReference::create('beside', 'beside')],
        );

        $transactionManager->begin();
        $failure = $this->failureOf($ecotone, 'order.store');
        $transactionManager->commit();

        self::assertSame('the order failed', $failure);
        self::assertSame(1, $ecotone->sendQueryWithRouting('order.attempts'));
    }

    public function test_a_retried_command_that_uses_no_database_opens_no_tagged_tempest_connection(): void
    {
        $container = new GenericContainer();
        GenericContainer::setInstance($container);
        $container->singleton(DatabaseConfig::class, TempestDatabaseConfigFactory::primary(self::CONFIG_TAG), tag: self::CONFIG_TAG);
        $handler = new class () {
            private int $attempts = 0;

            #[CommandHandler('order.count')]
            public function count(): void
            {
                if (++$this->attempts === 1) {
                    throw new RuntimeException('the order failed');
                }
            }

            #[QueryHandler('order.attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }
        };
        $ecotone = $this->bootstrapHandler(
            handler: $handler,
            connectionReference: TempestConnectionReference::create(self::CONFIG_TAG, DbalConnectionFactory::class),
            dbalConfiguration: DbalConfiguration::createWithDefaults()->withDeduplication(false)->withDeadLetter(false)->withDocumentStore(false)->withConsumerPositionTracking(false),
        );

        $ecotone->sendCommandWithRouting('order.count');

        self::assertSame(2, $ecotone->sendQueryWithRouting('order.attempts'));
        self::assertFalse($container->has(Connection::class, tag: self::CONFIG_TAG));
    }

    private function registerTempestConnection(?string $tag): Connection
    {
        if ($tag === null && ! str_starts_with((string) getenv('DATABASE_DSN'), 'pgsql')) {
            $this->markTestSkipped('The default Tempest connection is supported on PostgreSQL, other databases are reached through a tagged connection');
        }

        GenericContainer::setInstance(new GenericContainer());
        $tempestConnection = $this->openTempestConnection($tag);
        foreach (['DROP TABLE IF EXISTS tempest_transaction_orders', 'CREATE TABLE tempest_transaction_orders (failure VARCHAR(255))'] as $statement) {
            $tempestConnection->prepare($statement)->execute();
        }

        return $tempestConnection;
    }

    private function openTempestConnection(?string $tag): Connection
    {
        $databaseConfig = TempestDatabaseConfigFactory::primary($tag);
        $tempestConnection = new PDOConnection($databaseConfig);
        $tempestConnection->connect();
        GenericContainer::instance()->singleton(DatabaseConfig::class, $databaseConfig, tag: $tag);
        GenericContainer::instance()->singleton(Connection::class, $tempestConnection, tag: $tag);

        return $tempestConnection;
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

    private function connectionReference(?string $tag): TempestConnectionReference
    {
        return $tag === null
            ? TempestConnectionReference::defaultConnection()
            : TempestConnectionReference::create($tag, DbalConnectionFactory::class);
    }

    private function bootstrap(TempestConnectionReference $connectionReference, Connection $tempestConnection, array $connectionReferences = []): FlowTestSupport
    {
        $handlers = new class ($tempestConnection) {
            private int $attempts = 0;

            public function __construct(private Connection $tempestConnection)
            {
            }

            #[CommandHandler('order.store', endpointId: 'order.store.endpoint')]
            public function store(string $failure): void
            {
                $this->tempestConnection->prepare('INSERT INTO tempest_transaction_orders (failure) VALUES (?)')->execute([$failure]);
                if (++$this->attempts === 1 || $failure === 'always fails') {
                    throw new RuntimeException('the order failed');
                }
            }

            #[Deduplicated]
            #[CommandHandler('order.store.deduplicated', endpointId: 'order.store.deduplicated.endpoint')]
            public function storeDeduplicated(string $failure): void
            {
                $this->store($failure);
            }

            #[Deduplicated]
            #[WithoutDatabaseTransaction]
            #[CommandHandler('order.store.deduplicated.without.transaction', endpointId: 'order.store.deduplicated.without.transaction.endpoint')]
            public function storeDeduplicatedWithoutTransaction(string $failure): void
            {
                $this->store($failure);
            }

            #[QueryHandler('order.attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }
        };

        return $this->bootstrapHandler(handler: $handlers, connectionReference: $connectionReference, dbalConfiguration: DbalConfiguration::createWithDefaults(), connectionReferences: $connectionReferences);
    }

    private function bootstrapHandler(object $handler, TempestConnectionReference $connectionReference, DbalConfiguration $dbalConfiguration, array $connectionReferences = []): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            classesToResolve: [],
            containerOrAvailableServices: [$handler],
            extensionObjects: [
                $connectionReference,
                ...$connectionReferences,
                $dbalConfiguration->withTransactionOnCommandBus(false),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3),
            ],
            enabledModules: [ModulePackageList::TEMPEST_PACKAGE, ModulePackageList::DBAL_PACKAGE],
        );
    }
}
