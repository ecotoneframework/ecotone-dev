<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration\Transaction;

use ArrayObject;
use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\BusinessMethod;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\Deduplicated;
use Ecotone\Api\Attribute\InstantRetry;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Dbal\Attribute\CurrentConnection;
use Ecotone\Api\Dbal\Attribute\CurrentConnectionObjectManager;
use Ecotone\Api\Dbal\Attribute\DbalTransaction;
use Ecotone\Api\Dbal\Attribute\DbalWrite;
use Ecotone\Api\Dbal\DbalConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalMessagePublisherConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\ManagerRegistryConnectionFactory;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\InstantRetryConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Test\LicenceTesting;
use Fiber;
use Interop\Queue\ConnectionFactory;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Test\Ecotone\Dbal\DbalMessagingTestCase;
use Throwable;

/**
 * licence Apache-2.0
 * @internal
 */
final class CommandInsideOpenTransactionTest extends DbalMessagingTestCase
{
    public const TABLE = 'commands_in_transaction';
    public const COMMAND_ID = '0193a1c2-7b1e-7c3a-9d2e-5f6a7b8c9d0e';
    private const NOT_RETRIED_INSIDE_OPEN_TRANSACTION = 'Message failed inside a database transaction that was already open (one of the application, an outer command, a console command, an asynchronous message handler or a projection), so it was attempted once and not retried instantly. Let its exception leave the code that opened the transaction, so that the transaction is rolled back, and retry the whole transaction. The message of an asynchronous message handler is then left to the error handling of its consumer.';

    public function setUp(): void
    {
        parent::setUp();

        foreach ([$this->connectionForTenantA(), $this->connectionForTenantB()] as $connectionFactory) {
            $connection = self::connectionOf($connectionFactory);
            $connection->executeStatement('DROP TABLE IF EXISTS ' . self::TABLE);
            $connection->executeStatement('CREATE TABLE ' . self::TABLE . ' (command VARCHAR(50))');
        }
    }

    #[TestWith(['store', true])]
    #[TestWith(['store', false])]
    #[TestWith(['store.deduplicated', true])]
    #[TestWith(['store.deduplicated', false])]
    public function test_a_command_that_fails_once_reports_its_failure_to_the_transaction_of_the_application(string $routingKey, bool $instantRetry): void
    {
        $ecotone = $this->bootstrap(instantRetry: $instantRetry);

        $failure = $this->failureOf(fn () => $this->getConnection()->transactional(fn () => $this->send($ecotone, routingKey: $routingKey, failure: 'fails once')));

        self::assertSame('the command failed', $failure?->getMessage());
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame([], $this->stored());
        self::assertSame(0, $this->notifiedAfterRunning($ecotone));
    }

    #[TestWith(['store', true])]
    #[TestWith(['store', false])]
    #[TestWith(['store.deduplicated', true])]
    #[TestWith(['store.deduplicated', false])]
    public function test_a_transaction_of_the_application_rolled_back_by_a_failed_command_can_be_retried_as_a_whole(string $routingKey, bool $instantRetry): void
    {
        $ecotone = $this->bootstrap(instantRetry: $instantRetry);
        $transaction = fn () => $this->getConnection()->transactional(fn () => $this->send($ecotone, routingKey: $routingKey, failure: 'fails once'));

        try {
            $transaction();
        } catch (RuntimeException) {
        }
        $transaction();

        self::assertSame(['fails once'], $this->stored());
        self::assertSame(1, $this->notifiedAfterRunning($ecotone));
    }

    #[TestWith(['store', true])]
    #[TestWith(['store', false])]
    #[TestWith(['store.deduplicated', true])]
    #[TestWith(['store.deduplicated', false])]
    public function test_a_failing_command_caught_inside_the_transaction_of_the_application_is_attempted_once(string $routingKey, bool $instantRetry): void
    {
        $ecotone = $this->bootstrap(instantRetry: $instantRetry);

        $isCaught = $this->getConnection()->transactional(fn () => $this->failureOf(fn () => $this->send($ecotone, routingKey: $routingKey, failure: 'always fails')) !== null);

        self::assertTrue($isCaught);
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(['always fails'], $this->stored());
    }

    public function test_a_class_routed_command_is_attempted_once_inside_the_transaction_of_the_application(): void
    {
        $ecotone = $this->bootstrap();

        $this->getConnection()->transactional(fn () => $this->failureOf(fn () => $ecotone->sendCommand(new StoreInsideOpenTransaction('always fails'))));

        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(['always fails'], $this->stored());
    }

    #[TestWith(['store', true, 2])]
    #[TestWith(['store', false, 2])]
    #[TestWith(['store.deduplicated', true, 1])]
    #[TestWith(['store.deduplicated', false, 1])]
    public function test_resending_after_catching_the_failure_inside_the_transaction_of_the_application(string $routingKey, bool $instantRetry, int $expectedAttempts): void
    {
        $ecotone = $this->bootstrap(instantRetry: $instantRetry);

        $failure = $this->getConnection()->transactional(fn () => $this->failureOf(fn () => $this->send($ecotone, routingKey: $routingKey, failure: 'fails once')));
        $this->send($ecotone, routingKey: $routingKey, failure: 'fails once');

        self::assertSame('the command failed', $failure?->getMessage());
        self::assertSame($expectedAttempts, $ecotone->sendQueryWithRouting('attempts'));
    }

    #[TestWith(['store', true, 2])]
    #[TestWith(['store', false, 2])]
    #[TestWith(['store.deduplicated', true, 1])]
    #[TestWith(['store.deduplicated', false, 1])]
    public function test_resending_after_catching_the_failure_inside_an_outer_command(string $routingKey, bool $instantRetry, int $expectedAttempts): void
    {
        $ecotone = $this->bootstrap(instantRetry: $instantRetry);

        $ecotone->sendCommandWithRouting('outer', $routingKey);
        $attemptsInsideOuterCommand = $ecotone->sendQueryWithRouting('attempts');
        $this->send($ecotone, routingKey: $routingKey, failure: 'fails once');

        self::assertSame(1, $attemptsInsideOuterCommand);
        self::assertSame($expectedAttempts, $ecotone->sendQueryWithRouting('attempts'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_catching_and_committing_a_failed_deduplicated_command_preserves_its_partial_write_and_skips_resends(bool $instantRetry): void
    {
        $ecotone = $this->bootstrap(instantRetry: $instantRetry);
        $send = fn () => $this->send($ecotone, routingKey: 'store.deduplicated', failure: 'fails once');

        $this->getConnection()->transactional(function () use ($send): void {
            self::assertSame('the command failed', $this->failureOf($send)?->getMessage());
            $send();
        });
        $send();

        self::assertSame(['fails once'], $this->stored());
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(0, $this->notifiedAfterRunning($ecotone));
    }

    #[TestWith(['store'])]
    #[TestWith(['store.deduplicated'])]
    public function test_the_failed_statement_of_a_command_reaches_the_application_whose_transaction_it_broke(string $routingKey): void
    {
        $ecotone = $this->bootstrap();

        $this->expectException(TableNotFoundException::class);

        $this->getConnection()->transactional(fn () => $this->send($ecotone, routingKey: $routingKey, failure: 'fails in the database'));
    }

    public function test_a_deduplicated_command_can_be_sent_again_after_rolling_back_a_failed_statement(): void
    {
        $ecotone = $this->bootstrap();

        $failure = $this->failureOf(fn () => $this->getConnection()->transactional(fn () => $this->send($ecotone, routingKey: 'store.deduplicated', failure: 'fails in the database')));

        self::assertInstanceOf(TableNotFoundException::class, $failure);

        $this->send($ecotone, routingKey: 'store.deduplicated', failure: 'never fails');

        self::assertSame(['never fails'], $this->stored());
    }

    #[TestWith([CommandBus::class])]
    #[TestWith([CommandBusRetryingInsideOpenTransaction::class])]
    public function test_a_failed_command_that_an_open_transaction_kept_from_being_retried_is_logged_once(string $commandBus): void
    {
        $entries = new ArrayObject();
        $ecotone = $this->bootstrap(classes: [CommandBusRetryingInsideOpenTransaction::class], services: ['logger' => $this->logger($entries)], licenceKey: LicenceTesting::VALID_LICENCE);

        $this->getConnection()->transactional(fn () => $this->failureOf(fn () => $ecotone->getGateway($commandBus)->sendWithRouting('store', 'fails once')));

        self::assertSame([['level' => 'info', 'message' => self::NOT_RETRIED_INSIDE_OPEN_TRANSACTION, 'failure' => 'the command failed']], $this->loggedAboutOpenTransaction($entries));
    }

    public function test_a_command_that_would_not_have_been_retried_logs_nothing_about_an_open_transaction(): void
    {
        $entries = new ArrayObject();
        $ecotone = $this->bootstrap(classes: [CommandBusRetryingOtherFailures::class], services: ['logger' => $this->logger($entries)], licenceKey: LicenceTesting::VALID_LICENCE, instantRetry: false);

        $this->getConnection()->transactional(function () use ($ecotone): void {
            $this->send($ecotone, routingKey: 'store', failure: 'never fails');
            $this->failureOf(fn () => $this->send($ecotone, routingKey: 'store', failure: 'always fails'));
            $this->failureOf(fn () => $ecotone->getGateway(CommandBusRetryingOtherFailures::class)->sendWithRouting('store', 'always fails'));
        });

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame([], $this->loggedAboutOpenTransaction($entries));
    }

    public function test_a_command_retried_outside_of_any_transaction_logs_nothing_about_an_open_transaction(): void
    {
        $entries = new ArrayObject();
        $ecotone = $this->bootstrap(services: ['logger' => $this->logger($entries)]);

        $this->failureOf(fn () => $this->send($ecotone, routingKey: 'store', failure: 'always fails'));

        self::assertSame([], $this->loggedAboutOpenTransaction($entries));
    }

    #[TestWith(['store'])]
    #[TestWith(['store.deduplicated'])]
    public function test_a_command_outside_of_any_transaction_is_retried_and_stored_once(string $routingKey): void
    {
        $ecotone = $this->bootstrap();

        $this->send($ecotone, routingKey: $routingKey, failure: 'fails once');

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(['fails once'], $this->stored());
    }

    public function test_a_command_after_the_transaction_of_the_application_ended_is_retried(): void
    {
        $ecotone = $this->bootstrap();

        $this->getConnection()->transactional(fn () => $this->send($ecotone, routingKey: 'store', failure: 'never fails'));
        $this->send($ecotone, routingKey: 'store', failure: 'fails once');

        self::assertSame(['fails once', 'never fails'], $this->stored());
    }

    public function test_a_command_bus_with_its_own_instant_retry_does_not_retry_inside_the_transaction_of_the_application(): void
    {
        $ecotone = $this->bootstrap(classes: [CommandBusRetryingInsideOpenTransaction::class], licenceKey: LicenceTesting::VALID_LICENCE);
        $commandBus = $ecotone->getGateway(CommandBusRetryingInsideOpenTransaction::class);

        $failure = $this->getConnection()->transactional(fn () => $this->failureOf(fn () => $commandBus->sendWithRouting('store', 'fails once')));

        self::assertSame('the command failed', $failure?->getMessage());
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_consumer_outside_of_any_transaction_retries_a_failed_message(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommandWithRouting('fail.once.asynchronously');

        $ecotone->run('notifications');

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_consumer_started_inside_the_transaction_of_the_application_does_not_retry(): void
    {
        $ecotone = $this->bootstrap();
        $ecotone->sendCommandWithRouting('fail.once.asynchronously');

        $failure = $this->failureOf(fn () => $this->getConnection()->transactional(fn () => $ecotone->run('notifications', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1))));

        self::assertSame('the command failed', $failure?->getMessage());
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));

        $ecotone->run('notifications');

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_command_after_a_commit_the_database_refused_is_retried(): void
    {
        if (! $this->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $this->markTestSkipped('Only PostgreSQL checks a constraint when the transaction is committed');
        }
        $this->getConnection()->executeStatement('ALTER TABLE ' . self::TABLE . ' ADD CONSTRAINT command_stored_once UNIQUE (command) DEFERRABLE INITIALLY DEFERRED');
        $ecotone = $this->bootstrap();

        $refusedCommit = $this->failureOf(fn () => $ecotone->sendCommandWithRouting('storeTwice', 'stored twice'));
        $this->send($ecotone, routingKey: 'store', failure: 'fails once');

        self::assertInstanceOf(UniqueConstraintViolationException::class, $refusedCommit);
        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(['fails once'], $this->stored());
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_a_second_default_connection(): void
    {
        $this->assertOneAttemptOnSecondConnection(dbalConfiguration: $this->onTwoConnections());
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_deduplication_connection(): void
    {
        $this->assertOneAttemptOnSecondConnection(dbalConfiguration: DbalConfiguration::createWithDefaults()->withDeduplication(connectionReference: 'second'));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_dead_letter_connection(): void
    {
        $this->assertOneAttemptOnSecondConnection(dbalConfiguration: DbalConfiguration::createWithDefaults()->withDeadLetter(true, connectionReference: 'second'));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_document_store_connection(): void
    {
        $this->assertOneAttemptOnSecondConnection(dbalConfiguration: DbalConfiguration::createWithDefaults()->withDocumentStore(connectionReference: 'second'));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_orm_repository_connection(): void
    {
        $this->assertOneAttemptOnSecondConnection(dbalConfiguration: DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(isORMEnabled: true, relatedClasses: [], connectionReferenceName: 'second'));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_message_channel_connection(): void
    {
        $this->assertOneAttemptOnSecondConnection(extensionObjects: [DbalBackedMessageChannelBuilder::create('outbox', 'second')]);
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_message_publisher_connection(): void
    {
        $this->assertOneAttemptOnSecondConnection(extensionObjects: [DbalMessagePublisherConfiguration::create(publisherReferenceName: 'publisher', queueName: 'published', connectionReference: 'second')]);
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_business_method_connection(): void
    {
        $this->assertOneAttemptOnSecondConnection(classes: [StoreOnSecondConnection::class]);
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_connection_named_on_a_handler(): void
    {
        $handler = $this->handlerStoringOnNamedConnection();
        $this->assertOneAttemptOnSecondConnection(classes: [$handler::class], services: [$handler]);
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_object_manager_connection_named_on_a_handler(): void
    {
        $handler = $this->handlerStoringThroughNamedObjectManager();
        $this->assertOneAttemptOnSecondConnection(classes: [$handler::class], services: [$handler]);
    }

    private function assertOneAttemptOnSecondConnection(?DbalConfiguration $dbalConfiguration = null, array $extensionObjects = [], array $classes = [], array $services = []): void
    {
        $ecotone = $this->bootstrap(
            dbalConfiguration: $dbalConfiguration,
            classes: $classes,
            services: $services,
            extensionObjects: $extensionObjects,
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        $secondConnection = self::connectionOf($this->connectionForTenantB());

        $secondConnection->transactional(fn () => $this->failureOf(fn () => $ecotone->sendCommandWithRouting('withoutDatabase')));

        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_command_storing_on_the_connection_its_handler_names_leaves_nothing_behind_when_it_fails_inside_a_transaction_on_it(bool $throughObjectManager): void
    {
        $handler = $throughObjectManager ? $this->handlerStoringThroughNamedObjectManager() : $this->handlerStoringOnNamedConnection();
        $secondConnection = self::connectionOf($this->connectionForTenantB());
        $ecotone = $this->bootstrap(
            classes: [$handler::class],
            services: [$handler, 'second' => $this->connectionForTenantBWithManagerRegistry([])],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );

        $failure = $this->failureOf(fn () => $secondConnection->transactional(fn () => $ecotone->sendCommandWithRouting('storeOnNamedConnection')));

        self::assertSame('the command failed', $failure?->getMessage());
        self::assertSame([], $this->stored($this->connectionForTenantB()));
    }

    public function test_a_command_of_a_console_command_is_attempted_once_and_handled_when_the_console_command_runs_again(): void
    {
        $consoleCommand = new class () {
            #[ConsoleCommand('orders:store')]
            public function storeOrders(#[Reference] CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('store.deduplicated', 'fails once', metadata: [MessageHeaders::MESSAGE_ID => CommandInsideOpenTransactionTest::COMMAND_ID]);
            }
        };
        $ecotone = $this->bootstrap(classes: [$consoleCommand::class], services: [$consoleCommand]);

        $failure = $this->failureOf(static fn () => $ecotone->runConsoleCommand('orders:store', []));
        $attemptsOfFirstRun = $ecotone->sendQueryWithRouting('attempts');
        $storedByFirstRun = $this->stored();
        $ecotone->runConsoleCommand('orders:store', []);
        $ecotone->runConsoleCommand('orders:store', []);

        self::assertSame('the command failed', $failure?->getMessage());
        self::assertSame(1, $attemptsOfFirstRun);
        self::assertSame([], $storedByFirstRun);
        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(['fails once'], $this->stored());
    }

    public function test_a_command_is_retried_while_the_application_holds_a_transaction_on_a_connection_ecotone_does_not_use(): void
    {
        $ecotone = $this->bootstrap();
        $secondConnection = self::connectionOf($this->connectionForTenantB());

        $secondConnection->transactional(fn () => $ecotone->sendCommandWithRouting('withoutDatabase'));

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_command_is_not_retried_while_an_outer_transaction_on_another_connection_is_open_after_an_inner_transaction_ended(): void
    {
        $ecotone = $this->bootstrap(
            dbalConfiguration: $this->onTwoConnections(),
            classes: [TransactionOnSecondConnection::class],
            services: ['second' => $this->connectionForTenantB()],
        );

        $ecotone->getGateway(TransactionOnSecondConnection::class)->sendInnerCommands();

        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(['fails once', 'first'], $this->stored($this->connectionForTenantB()));
    }

    public function test_a_command_is_not_retried_while_the_application_holds_a_transaction_on_another_connection(): void
    {
        $ecotone = $this->bootstrap(dbalConfiguration: $this->onTwoConnections(), services: ['second' => $this->connectionForTenantB()]);
        $secondConnection = self::connectionOf($this->connectionForTenantB());

        $failure = $secondConnection->transactional(fn () => $this->failureOf(fn () => $this->send($ecotone, routingKey: 'store', failure: 'fails once')));

        self::assertSame('the command failed', $failure?->getMessage());
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_command_is_not_retried_while_the_application_holds_a_transaction_on_the_connection_of_a_message_channel(): void
    {
        $ecotone = $this->bootstrap(services: ['outbox' => $this->connectionForTenantB()], channelConnection: 'outbox');
        $outboxConnection = self::connectionOf($this->connectionForTenantB());

        $outboxConnection->transactional(fn () => $this->failureOf(fn () => $this->send($ecotone, routingKey: 'store', failure: 'always fails')));

        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_applications_doctrine_connection(): void
    {
        $this->assertOneAttemptOnApplicationConnection(DbalConnection::create($this->getConnection()));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_a_doctrine_connection_with_copies_for_concurrent_executions(): void
    {
        $this->assertOneAttemptOnApplicationConnection(DbalConnection::createWithCopiesForConcurrentExecutions($this->getConnection()));
    }

    #[TestWith(['routed', 'second', 'second'])]
    #[TestWith(['routed', 'mysql://private:secret@orders', '[redacted]'])]
    #[TestWith(['class', 'second', 'second'])]
    #[TestWith(['custom', 'second', 'second'])]
    #[TestWith(['consumer', 'second', 'second'])]
    public function test_a_failed_registry_lookup_prevents_repeating_a_write_only_for_the_affected_dispatch(string $path, string $reference, string $loggedName): void
    {
        $connection = self::connectionOf($this->connectionForTenantB());
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static function () use ($connection): Connection {
            if ($connection->isTransactionActive()) {
                throw new RuntimeException('mysql://private:secret@orders');
            }

            return $connection;
        });
        $handler = new class ($connection) {
            public function __construct(private Connection $connection)
            {
            }

            #[CommandHandler('writeOnRegistryConnection')]
            public function write(): void
            {
                $this->connection->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => 'order']);
                throw new RuntimeException('order failed');
            }

            #[CommandHandler]
            public function writeByClass(WriteOnRegistryConnection $command): void
            {
                $this->write();
            }

            #[Asynchronous('notifications')]
            #[CommandHandler('writeAsynchronously', endpointId: 'writeAsynchronously.endpoint')]
            public function writeAsynchronously(): void
            {
                if ($this->connection->isTransactionActive()) {
                    $this->write();
                }
            }
        };
        $entries = new ArrayObject();
        $ecotone = $this->bootstrap(
            dbalConfiguration: $this->withoutTransactionOnCommandBus()->withDocumentStore(connectionReference: $reference),
            classes: [$handler::class, CommandBusRetryingInsideOpenTransaction::class],
            services: [$handler, $reference => new ManagerRegistryConnectionFactory($registry), 'logger' => $this->logger($entries)],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
        if ($path === 'consumer') {
            $ecotone->sendCommandWithRouting('writeAsynchronously');
        }
        $dispatch = match ($path) {
            'routed' => fn () => $ecotone->sendCommandWithRouting('writeOnRegistryConnection'),
            'class' => fn () => $ecotone->sendCommand(new WriteOnRegistryConnection()),
            'custom' => fn () => $ecotone->getGateway(CommandBusRetryingInsideOpenTransaction::class)->sendWithRouting('writeOnRegistryConnection'),
            'consumer' => fn () => $ecotone->run('notifications', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 1)),
        };
        $failure = $connection->transactional(fn () => $this->failureOf($dispatch));

        self::assertSame('order failed', $failure?->getMessage());
        self::assertSame(['order'], $this->stored($this->connectionForTenantB()));
        self::assertContains('Could not inspect the transaction on connection "' . $loggedName . '" (RuntimeException). Instant retries are disabled for this dispatch. Check the connection factory and roll back before retrying.', array_column($entries->getArrayCopy(), 'message'));
        self::assertStringNotContainsString('secret', json_encode($entries->getArrayCopy(), JSON_THROW_ON_ERROR));

        if ($path === 'consumer') {
            $ecotone->sendCommandWithRouting('fail.once.asynchronously');
            $ecotone->run('notifications');
        } elseif ($path === 'custom') {
            $ecotone->getGateway(CommandBusRetryingInsideOpenTransaction::class)->sendWithRouting('withoutDatabase');
        } else {
            $ecotone->sendCommandWithRouting('withoutDatabase');
        }

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_on_the_applications_manager_registry(): void
    {
        $this->assertOneAttemptOnApplicationConnection(DbalConnection::fromConnectionFactory(self::prepareConnection()));
    }

    private function assertOneAttemptOnApplicationConnection(ConnectionFactory $connectionFactory): void
    {
        $connection = $this->getConnection();
        $ecotone = $this->bootstrap(services: [DbalConnectionFactory::class => $connectionFactory]);

        $connection->transactional(fn () => $this->failureOf(fn () => $this->send($ecotone, routingKey: 'store.deduplicated', failure: 'fails once')));

        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(['fails once'], $this->stored());
    }

    public function test_a_command_without_a_tenant_is_retried_when_connections_are_chosen_by_tenant(): void
    {
        $ecotone = $this->bootstrapWithTenants($this->withoutTransactionOnCommandBus());

        $ecotone->sendCommandWithRouting('withoutDatabase');

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_command_is_not_retried_inside_a_transaction_the_application_opened_on_the_connection_of_its_tenant(): void
    {
        $ecotone = $this->bootstrapWithTenants($this->withoutTransactionOnCommandBus());
        $connectionOfTenant = self::connectionOf($this->connectionForTenantB());

        $failure = $connectionOfTenant->transactional(fn () => $this->failureOf(fn () => $ecotone->sendCommandWithRouting('withoutDatabase', metadata: ['tenant' => 'tenant_b'])));

        self::assertSame('the command failed', $failure?->getMessage());
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_command_of_one_tenant_is_retried_and_stored_once_inside_a_transaction_on_the_connection_of_another_tenant(): void
    {
        $handler = new class () {
            private int $attempts = 0;

            #[CommandHandler('storeForTenant')]
            public function storeForTenant(#[CurrentConnection] Connection $connection): void
            {
                $connection->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => 'of tenant b']);
                if (++$this->attempts === 1) {
                    throw new RuntimeException('the command failed');
                }
            }
        };
        $ecotone = $this->bootstrapWithTenants(DbalConfiguration::createWithDefaults(), handlers: [$handler]);
        $connectionOfTenantA = self::connectionOf($this->connectionForTenantA());

        $connectionOfTenantA->transactional(static fn () => $ecotone->sendCommandWithRouting('storeForTenant', metadata: ['tenant' => 'tenant_b']));

        self::assertSame(['of tenant b'], $this->stored($this->connectionForTenantB()));
        self::assertSame([], $this->stored($this->connectionForTenantA()));
    }

    public function test_a_command_for_a_tenant_is_attempted_once_when_its_caller_runs_inside_the_default_connection_transaction(): void
    {
        $handler = new class () {
            private int $calls = 0;

            #[WithoutDatabaseTransaction]
            #[CommandHandler('placeOrder')]
            public function placeOrder(#[Reference] CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('reserveStock', metadata: ['tenant' => 'tenant_a']);
            }

            #[CommandHandler('reserveStock')]
            public function reserveStock(#[CurrentConnection] Connection $connection): void
            {
                $connection->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => 'reserved']);
                if (++$this->calls === 1) {
                    throw new RuntimeException('tenant inventory unavailable');
                }
            }

            #[QueryHandler('reservation.attempts')]
            public function attempts(): int
            {
                return $this->calls;
            }
        };
        $ecotone = $this->bootstrapWithTenants(
            dbalConfiguration: DbalConfiguration::createWithDefaults(),
            handlers: [$handler],
            multiTenantConfiguration: MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection'], defaultConnectionName: 'tenant_b_connection'),
        );
        $defaultConnection = self::connectionOf($this->connectionForTenantB());
        $order = static function () use ($ecotone, $defaultConnection): void {
            $defaultConnection->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => 'order']);
            $ecotone->sendCommandWithRouting('placeOrder');
        };

        $failure = $this->failureOf(static fn () => $defaultConnection->transactional($order));

        self::assertSame('tenant inventory unavailable', $failure?->getMessage());
        self::assertSame(1, $ecotone->sendQueryWithRouting('reservation.attempts'));
        self::assertSame([], $this->stored($this->connectionForTenantA()));
        self::assertSame([], $this->stored($this->connectionForTenantB()));

        $defaultConnection->transactional($order);

        self::assertSame(2, $ecotone->sendQueryWithRouting('reservation.attempts'));
        self::assertSame(['reserved'], $this->stored($this->connectionForTenantA()));
        self::assertSame(['order'], $this->stored($this->connectionForTenantB()));
    }

    public function test_a_command_without_a_tenant_is_not_retried_inside_a_transaction_on_the_default_connection_of_the_tenants(): void
    {
        $ecotone = $this->bootstrapWithTenants(
            $this->withoutTransactionOnCommandBus(),
            multiTenantConfiguration: MultiTenantConfiguration::createWithDefaultConnection(tenantHeaderName: 'tenant', tenantToConnectionMapping: ['tenant_a' => 'tenant_a_connection'], defaultConnectionName: 'tenant_b_connection'),
        );
        $defaultConnection = self::connectionOf($this->connectionForTenantB());

        $failure = $defaultConnection->transactional(fn () => $this->failureOf(static fn () => $ecotone->sendCommandWithRouting('withoutDatabase')));

        self::assertSame('the command failed', $failure?->getMessage());
        self::assertSame(1, $ecotone->sendQueryWithRouting('attempts'));
    }

    public function test_a_new_execution_retries_while_the_original_database_connection_has_an_open_transaction(): void
    {
        $original = $this->getConnection();
        $connectionFactory = DbalConnection::createWithCopiesForConcurrentExecutions($original);
        $ecotone = $this->bootstrap(services: [DbalConnectionFactory::class => $connectionFactory]);
        $otherExecution = new Fiber(static fn () => $ecotone->sendCommandWithRouting('withoutDatabase'));

        $original->transactional(static fn () => $otherExecution->start());

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_command_is_retried_while_another_execution_holds_a_transaction_of_the_application(bool $copyExistingConnection): void
    {
        $this->skipWhenTwoConnectionsCannotWriteAtOnce();
        $connectionFactory = $copyExistingConnection
            ? DbalConnection::createWithCopiesForConcurrentExecutions($this->getConnection())
            : new DbalConnectionFactory(self::databaseDsn());
        $ecotone = $this->bootstrap(services: [DbalConnectionFactory::class => $connectionFactory]);

        $insideTransaction = new Fiber(fn () => self::connectionOf($connectionFactory)->transactional(function () use ($ecotone): ?Throwable {
            Fiber::suspend();

            return $this->failureOf(fn () => $this->send($ecotone, routingKey: 'store', failure: 'always fails'));
        }));
        $insideTransaction->start();
        $this->send($ecotone, routingKey: 'store', failure: 'fails once');
        $attemptsOutsideTransaction = $ecotone->sendQueryWithRouting('attempts');
        $insideTransaction->resume();

        self::assertSame(2, $attemptsOutsideTransaction);
        self::assertSame(3, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame('the command failed', $insideTransaction->getReturn()?->getMessage());
        self::assertSame(['always fails', 'fails once'], $this->stored());
    }

    public function test_a_command_is_retried_while_another_execution_is_inside_a_transaction_ecotone_opened(): void
    {
        $this->skipWhenTwoConnectionsCannotWriteAtOnce();
        $ecotone = $this->bootstrap(services: [DbalConnectionFactory::class => new DbalConnectionFactory(self::databaseDsn())]);

        $insideTransaction = new Fiber(static fn () => $ecotone->sendCommandWithRouting('storeAndSuspend', 'suspended'));
        $insideTransaction->start();
        $this->send($ecotone, routingKey: 'store', failure: 'fails once');
        $storedWhileSuspended = $this->stored();
        $insideTransaction->resume();

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(['fails once'], $storedWhileSuspended);
        self::assertSame(['fails once', 'suspended'], $this->stored());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_a_retried_command_that_uses_no_database_opens_no_connection(bool $throughRegistry): void
    {
        $this->skipWhenTwoConnectionsCannotWriteAtOnce();
        $handler = new class () {
            private int $attempts = 0;

            #[CommandHandler('withoutDatabase')]
            public function withoutDatabase(): void
            {
                if (++$this->attempts === 1) {
                    throw new RuntimeException('the command failed');
                }
            }

            #[QueryHandler('attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }
        };
        $openBefore = $this->identifiersOfOpenConnections();
        $factory = new DbalConnectionFactory(self::databaseDsn());
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$handler::class],
            containerOrAvailableServices: [$handler, DbalConnectionFactory::class => $throughRegistry ? DbalConnection::fromConnectionFactory($factory) : $factory],
            extensionObjects: [
                DbalConfiguration::createWithDefaults()
                    ->withTransactionOnCommandBus(false)
                    ->withClearAndFlushObjectManagerOnCommandBus(false)
                    ->withDeduplication(false)
                    ->withDeadLetter(false)
                    ->withDocumentStore(false)
                    ->withConsumerPositionTracking(false),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );

        $ecotone->sendCommandWithRouting('withoutDatabase');

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
        self::assertSame(0, $this->connectionsOpenedSince($openBefore));
    }

    public function test_a_command_is_retried_in_an_application_that_registered_no_connection(): void
    {
        $handler = new class () {
            private int $attempts = 0;

            #[CommandHandler('withoutDatabase')]
            public function withoutDatabase(): void
            {
                if (++$this->attempts === 1) {
                    throw new RuntimeException('the command failed');
                }
            }

            #[QueryHandler('attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }
        };
        $ecotone = $this->bootstrapFlowTesting(
            [$handler::class],
            [$handler],
            extensionObjects: [
                DbalConfiguration::createWithDefaults()
                    ->withTransactionOnCommandBus(false)
                    ->withClearAndFlushObjectManagerOnCommandBus(false)
                    ->withDeduplication(false)
                    ->withDeadLetter(false)
                    ->withDocumentStore(false)
                    ->withConsumerPositionTracking(false),
                InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );

        $ecotone->sendCommandWithRouting('withoutDatabase');

        self::assertSame(2, $ecotone->sendQueryWithRouting('attempts'));
    }

    private function handlerStoringOnNamedConnection(): object
    {
        return new class () {
            private int $attempts = 0;

            #[CommandHandler('storeOnNamedConnection')]
            public function store(#[CurrentConnection('second')] Connection $connection): void
            {
                $connection->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => 'on named connection']);
                if (++$this->attempts === 1) {
                    throw new RuntimeException('the command failed');
                }
            }
        };
    }

    private function handlerStoringThroughNamedObjectManager(): object
    {
        return new class () {
            private int $attempts = 0;

            #[CommandHandler('storeOnNamedConnection')]
            public function store(#[CurrentConnectionObjectManager('second')] EntityManagerInterface $entityManager): void
            {
                $entityManager->getConnection()->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => 'on named connection']);
                if (++$this->attempts === 1) {
                    throw new RuntimeException('the command failed');
                }
            }
        };
    }

    private function onTwoConnections(): DbalConfiguration
    {
        return DbalConfiguration::createWithDefaults()
            ->withDefaultConnectionReferenceNames([DbalConnectionFactory::class, 'second'])
            ->withDeduplication(connectionReference: DbalConnectionFactory::class)
            ->withDeadLetter(true, connectionReference: DbalConnectionFactory::class);
    }

    private function send(FlowTestSupport $ecotone, string $routingKey, string $failure): void
    {
        $ecotone->sendCommandWithRouting($routingKey, $failure, metadata: [MessageHeaders::MESSAGE_ID => self::COMMAND_ID]);
    }

    private function logger(ArrayObject $entries): LoggerInterface
    {
        return new class ($entries) extends AbstractLogger {
            public function __construct(private ArrayObject $entries)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->entries[] = [
                    'level' => $level,
                    'message' => (string) $message,
                    'failure' => ($context['exception'] ?? null)?->getMessage(),
                ];
            }
        };
    }

    private function loggedAboutOpenTransaction(ArrayObject $entries): array
    {
        return array_values(array_filter($entries->getArrayCopy(), static fn (array $entry): bool => str_contains($entry['message'], 'already open')));
    }

    private function failureOf(Closure $send): ?Throwable
    {
        try {
            $send();
        } catch (Throwable $exception) {
            return $exception;
        }

        return null;
    }

    public static function connectionOf(ConnectionFactory $connectionFactory): Connection
    {
        $context = $connectionFactory->createContext();
        assert(method_exists($context, 'getDbalConnection'));

        return $context->getDbalConnection();
    }

    private function stored(?ConnectionFactory $connectionFactory = null): array
    {
        return self::connectionOf($connectionFactory ?? $this->getConnectionFactory())
            ->fetchFirstColumn('SELECT command FROM ' . self::TABLE . ' ORDER BY command');
    }

    private function notifiedAfterRunning(FlowTestSupport $ecotone): int
    {
        $ecotone->run('notifications');

        return $ecotone->sendQueryWithRouting('notified');
    }

    private function withoutTransactionOnCommandBus(): DbalConfiguration
    {
        return DbalConfiguration::createWithDefaults()->withTransactionOnCommandBus(false)->withClearAndFlushObjectManagerOnCommandBus(false);
    }

    private function bootstrapWithTenants(DbalConfiguration $dbalConfiguration, array $handlers = [], ?MultiTenantConfiguration $multiTenantConfiguration = null): FlowTestSupport
    {
        return $this->bootstrap(
            dbalConfiguration: $dbalConfiguration,
            classes: array_map(static fn (object $handler): string => $handler::class, $handlers),
            services: [...$handlers, 'tenant_a_connection' => $this->connectionForTenantA(), 'tenant_b_connection' => $this->connectionForTenantB()],
            extensionObjects: [$multiTenantConfiguration ?? MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection'])],
            licenceKey: LicenceTesting::VALID_LICENCE,
            withDefaultConnection: false,
        );
    }

    private function bootstrap(
        ?DbalConfiguration $dbalConfiguration = null,
        bool $instantRetry = true,
        array $classes = [],
        array $services = [],
        array $extensionObjects = [],
        ?string $licenceKey = null,
        string $channelConnection = DbalConnectionFactory::class,
        bool $withDefaultConnection = true,
    ): FlowTestSupport {
        $dbalConfiguration ??= DbalConfiguration::createWithDefaults();
        $handlers = new class () {
            private int $attempts = 0;
            private int $notified = 0;

            #[CommandHandler('store', endpointId: 'store.endpoint')]
            public function store(string $failure, #[Reference] CommandBus $commandBus, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $commandBus->sendWithRouting('notify');
                $connection = CommandInsideOpenTransactionTest::connectionOf($connectionFactory);
                $connection->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => $failure]);
                if ($failure === 'never fails') {
                    return;
                }
                $this->attempts++;
                if ($failure === 'fails in the database') {
                    $connection->executeStatement('INSERT INTO no_such_table (id) VALUES (1)');
                }
                if ($failure === 'always fails' || $this->attempts === 1) {
                    throw new RuntimeException('the command failed');
                }
            }

            #[Deduplicated]
            #[CommandHandler('store.deduplicated', endpointId: 'store.deduplicated.endpoint')]
            public function storeDeduplicated(string $failure, #[Reference] CommandBus $commandBus, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->store(failure: $failure, commandBus: $commandBus, connectionFactory: $connectionFactory);
            }

            #[CommandHandler]
            public function storeByClass(StoreInsideOpenTransaction $command, #[Reference] CommandBus $commandBus, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $this->store(failure: $command->failure, commandBus: $commandBus, connectionFactory: $connectionFactory);
            }

            #[CommandHandler('outer')]
            public function outer(string $routingKey, #[Reference] CommandBus $commandBus): void
            {
                try {
                    $commandBus->sendWithRouting($routingKey, 'fails once', metadata: [MessageHeaders::MESSAGE_ID => CommandInsideOpenTransactionTest::COMMAND_ID]);
                } catch (RuntimeException) {
                }
            }

            #[CommandHandler('storeTwice')]
            public function storeTwice(string $command, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                $connection = CommandInsideOpenTransactionTest::connectionOf($connectionFactory);
                $connection->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => $command]);
                $connection->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => $command]);
            }

            #[CommandHandler('storeAndSuspend')]
            public function storeAndSuspend(string $command, #[Reference(DbalConnectionFactory::class)] ConnectionFactory $connectionFactory): void
            {
                CommandInsideOpenTransactionTest::connectionOf($connectionFactory)->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => $command]);
                Fiber::suspend();
            }

            #[CommandHandler('withoutDatabase')]
            public function withoutDatabase(): void
            {
                if (++$this->attempts === 1) {
                    throw new RuntimeException('the command failed');
                }
            }

            #[CommandHandler('sendInnerCommands')]
            public function sendInnerCommands(#[Reference] CommandBus $commandBus): void
            {
                $commandBus->sendWithRouting('storeOnSecondConnection', 'first');
                try {
                    $commandBus->sendWithRouting('storeOnSecondConnection', 'fails once');
                } catch (RuntimeException) {
                }
            }

            #[CommandHandler('storeOnSecondConnection')]
            public function storeOnSecondConnection(string $command, #[Reference('second')] ConnectionFactory $secondConnectionFactory): void
            {
                CommandInsideOpenTransactionTest::connectionOf($secondConnectionFactory)->insert(CommandInsideOpenTransactionTest::TABLE, ['command' => $command]);
                if ($command === 'fails once' && ++$this->attempts === 1) {
                    throw new RuntimeException('the command failed');
                }
            }

            #[Asynchronous('notifications')]
            #[CommandHandler('notify', endpointId: 'notify.endpoint')]
            public function notify(): void
            {
                $this->notified++;
            }

            #[Asynchronous('notifications')]
            #[CommandHandler('fail.once.asynchronously', endpointId: 'fail.once.asynchronously.endpoint')]
            public function failOnceAsynchronously(): void
            {
                if (++$this->attempts === 1) {
                    throw new RuntimeException('the command failed');
                }
            }

            #[QueryHandler('attempts')]
            public function attempts(): int
            {
                return $this->attempts;
            }

            #[QueryHandler('notified')]
            public function notified(): int
            {
                return $this->notified;
            }
        };

        $services += $withDefaultConnection ? [DbalConnectionFactory::class => $this->getConnectionFactory()] : [];
        $services += ['second' => $this->connectionForTenantB()];

        return $this->bootstrapFlowTesting(
            [$handlers::class, ...$classes],
            [$handlers, ...$services],
            extensionObjects: [
                $dbalConfiguration,
                DbalBackedMessageChannelBuilder::create('notifications', $channelConnection),
                ...$extensionObjects,
                ...match (true) {
                    ! $instantRetry => [InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(false)],
                    ! $dbalConfiguration->transactionOnCommandBus => [InstantRetryConfiguration::createWithDefaults()->withCommandBusRetry(true, 3)],
                    default => [],
                },
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: $licenceKey,
        );
    }
}

final class WriteOnRegistryConnection
{
}

final class StoreInsideOpenTransaction
{
    public function __construct(public readonly string $failure)
    {
    }
}

#[InstantRetry(retryTimes: 3)]
interface CommandBusRetryingInsideOpenTransaction extends CommandBus
{
}

interface TransactionOnSecondConnection
{
    #[DbalTransaction(['second'])]
    #[BusinessMethod('sendInnerCommands')]
    public function sendInnerCommands(): void;
}

#[InstantRetry(retryTimes: 3, exceptions: [LogicException::class])]
interface CommandBusRetryingOtherFailures extends CommandBus
{
}

interface StoreOnSecondConnection
{
    #[DbalWrite('INSERT INTO commands_in_transaction (command) VALUES (:command)', 'second')]
    public function store(string $command): void;
}
