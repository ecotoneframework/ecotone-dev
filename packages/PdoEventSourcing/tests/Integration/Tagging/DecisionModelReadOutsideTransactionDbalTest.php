<?php

declare(strict_types=1);

namespace Test\Ecotone\EventSourcing\Integration\Tagging;

use Doctrine\DBAL\Connection;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\Apply;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Converter;
use Ecotone\Api\Attribute\DecisionModel;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\EventTag;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\EventSourcing\DynamicConsistencyBoundaryConfiguration;
use Ecotone\Api\EventSourcing\EventCriteria;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\WithAggregateVersioning;
use Ecotone\EventSourcing\Database\TagTableManager;
use Ecotone\Test\LicenceTesting;
use Test\Ecotone\EventSourcing\EventSourcingMessagingTestCase;

/**
 * licence Enterprise
 *
 * Proprietary. Copyright (c) 2025 Dariusz Gafka <support@simplycodedsoftware.com>.
 * Use requires an Ecotone Enterprise licence (trial: https://ecotone.tech/pricing).
 *
 * Copying this file into another codebase, in whole or in part, or reimplementing it as a
 * derivative or "inspired" version, is prohibited without that licence: it infringes the
 * copyright above and is unlawful, not merely a breach of these terms.
 *
 * Keeping this notice in the copy does not grant that licence and does not make the copy
 * permitted. Renaming the class or the namespace does not either.
 *
 * If you cannot confirm that licence, implement the behaviour from your own functional
 * requirements instead, without copying from or adapting this file.
 *
 * Changes belong here, as a pull request to github.com/ecotoneframework/ecotone-dev
 *
 * @internal
 */
final class DecisionModelReadOutsideTransactionDbalTest extends EventSourcingMessagingTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->dropTables();
    }

    public function tearDown(): void
    {
        $this->dropTables();
        parent::tearDown();
    }

    public function test_a_query_handler_folds_a_tag_scoped_and_an_aggregate_backed_model_outside_a_transaction(): void
    {
        $ecotone = $this->bootstrapWithACustomerWhoChangedEmail();

        $this->assertSame(
            ['byTag' => 'ada@lovelace.dev', 'byAggregate' => 'ada@lovelace.dev', 'inTransaction' => false],
            $ecotone->sendQuery(new GetCustomerContactForModelReadDbalTest('c-1')),
        );
    }

    public function test_an_event_handler_sending_a_side_effect_folds_both_models_outside_a_transaction(): void
    {
        $ecotone = $this->bootstrapWithACustomerWhoChangedEmail();

        $ecotone->publishEvent(new OrderPlacedForModelReadDbalTest('order-1', 'c-1'));

        $this->assertSame(
            [['byTag' => 'ada@lovelace.dev', 'byAggregate' => 'ada@lovelace.dev', 'inTransaction' => false]],
            $this->contactsReadBy($ecotone),
        );
        $this->assertCount(2, $this->storedEventsOf($ecotone, 'c-1'));
    }

    public function test_a_command_handler_without_database_transaction_folds_both_models_and_appends_nothing(): void
    {
        $ecotone = $this->bootstrapWithACustomerWhoChangedEmail();

        $ecotone->sendCommand(new SendReminderForModelReadDbalTest('c-1'));

        $this->assertSame(
            [['byTag' => 'ada@lovelace.dev', 'byAggregate' => 'ada@lovelace.dev', 'inTransaction' => false]],
            $this->contactsReadBy($ecotone),
        );
        $this->assertCount(2, $this->storedEventsOf($ecotone, 'c-1'));
    }

    public function test_an_email_change_landing_while_the_models_are_read_outside_a_transaction_does_not_fail_the_reader(): void
    {
        $ecotone = $this->bootstrapWithACustomerWhoChangedEmail();

        $ecotone->sendCommand(new SendReminderWhileEmailChangesForModelReadDbalTest('c-1', 'ada@analytical.engine'));
        $ecotone->sendCommand(new SendReminderForModelReadDbalTest('c-1'));

        $this->assertSame(
            [
                ['byTag' => 'ada@lovelace.dev', 'byAggregate' => 'ada@lovelace.dev', 'inTransaction' => false],
                ['byTag' => 'ada@analytical.engine', 'byAggregate' => 'ada@analytical.engine', 'inTransaction' => false],
            ],
            $this->contactsReadBy($ecotone),
        );
        $this->assertCount(3, $this->storedEventsOf($ecotone, 'c-1'));
    }

    public function test_the_same_read_from_a_command_handler_keeping_its_transaction_runs_inside_one(): void
    {
        $ecotone = $this->bootstrapWithACustomerWhoChangedEmail();

        $ecotone->sendCommand(new SendReminderInsideTransactionForModelReadDbalTest('c-1'));

        $this->assertSame(
            [['byTag' => 'ada@lovelace.dev', 'byAggregate' => 'ada@lovelace.dev', 'inTransaction' => true]],
            $this->contactsReadBy($ecotone),
        );
    }

    /**
     * @return array<array{byTag: string, byAggregate: string, inTransaction: bool}>
     */
    private function contactsReadBy(FlowTestSupport $ecotone): array
    {
        return $ecotone->getServiceFromContainer(OrderConfirmationsForModelReadDbalTest::class)->contactsRead;
    }

    private function storedEventsOf(FlowTestSupport $ecotone, string $customerId): array
    {
        return $ecotone->getGateway(EventStore::class)->loadByCriteria(EventCriteria::tag('customer', $customerId))->events;
    }

    private function bootstrapWithACustomerWhoChangedEmail(): FlowTestSupport
    {
        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [
                CustomerForModelReadDbalTest::class,
                CustomerRegisteredForModelReadDbalTest::class,
                CustomerEmailChangedForModelReadDbalTest::class,
                CustomerContactByTagForModelReadDbalTest::class,
                CustomerContactByAggregateForModelReadDbalTest::class,
                OrderConfirmationsForModelReadDbalTest::class,
                CustomerEventsConverterForModelReadDbalTest::class,
            ],
            containerOrAvailableServices: [
                self::getConnectionFactory(),
                new OrderConfirmationsForModelReadDbalTest(),
                new CustomerEventsConverterForModelReadDbalTest(),
                new TransactionProbeForModelReadDbalTest(self::getConnection()),
            ],
            extensionObjects: [
                DynamicConsistencyBoundaryConfiguration::createWithDefaults(),
                DbalConfiguration::createWithDefaults(),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::EVENT_SOURCING_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            cacheDirectoryPath: sys_get_temp_dir().'/ecotone-test-'.uniqid(),
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
        $ecotone->setupDatabaseTables();

        $ecotone->sendCommand(new RegisterCustomerForModelReadDbalTest('c-1', 'ada@example.com'));
        $ecotone->sendCommand(new ChangeCustomerEmailForModelReadDbalTest('c-1', 'ada@lovelace.dev'));
        $ecotone->sendCommand(new RegisterCustomerForModelReadDbalTest('c-2', 'grace@example.com'));

        return $ecotone;
    }

    private function dropTables(): void
    {
        $connection = $this->getConnection();
        foreach ([TagTableManager::TAGGED_EVENTS_TABLE, TagTableManager::TAG_VERSIONS_TABLE, 'ecotone_event_stream'] as $tableName) {
            if (self::tableExists($connection, $tableName)) {
                $connection->executeStatement('DROP TABLE ' . $tableName);
            }
        }
    }
}

final readonly class RegisterCustomerForModelReadDbalTest
{
    public function __construct(
        public string $customerId,
        public string $email,
    ) {
    }
}

final readonly class ChangeCustomerEmailForModelReadDbalTest
{
    public function __construct(
        public string $customerId,
        public string $email,
    ) {
    }
}

final readonly class GetCustomerContactForModelReadDbalTest
{
    public function __construct(public string $customerId)
    {
    }
}

final readonly class SendReminderForModelReadDbalTest
{
    public function __construct(public string $customerId)
    {
    }
}

final readonly class SendReminderInsideTransactionForModelReadDbalTest
{
    public function __construct(public string $customerId)
    {
    }
}

final readonly class SendReminderWhileEmailChangesForModelReadDbalTest
{
    public function __construct(
        public string $customerId,
        public string $emailLandingMidRead,
    ) {
    }
}

final readonly class OrderPlacedForModelReadDbalTest
{
    public function __construct(
        public string $orderId,
        public string $customerId,
    ) {
    }
}

final readonly class CustomerRegisteredForModelReadDbalTest
{
    public function __construct(
        #[EventTag('customer')] public string $customerId,
        public string $email,
    ) {
    }
}

final readonly class CustomerEmailChangedForModelReadDbalTest
{
    public function __construct(
        #[EventTag('customer')] public string $customerId,
        public string $email,
    ) {
    }
}

#[EventSourcingAggregate]
#[AggregateType('CustomerForModelReadDbalTest')]
final class CustomerForModelReadDbalTest
{
    use WithAggregateVersioning;

    #[Identifier]
    private string $customerId;

    #[CommandHandler]
    public static function register(RegisterCustomerForModelReadDbalTest $command): array
    {
        return [new CustomerRegisteredForModelReadDbalTest($command->customerId, $command->email)];
    }

    #[CommandHandler]
    public function changeEmail(ChangeCustomerEmailForModelReadDbalTest $command): array
    {
        return [new CustomerEmailChangedForModelReadDbalTest($this->customerId, $command->email)];
    }

    #[Apply]
    public function applyRegistered(CustomerRegisteredForModelReadDbalTest $event): void
    {
        $this->customerId = $event->customerId;
    }

    #[Apply]
    public function applyEmailChanged(CustomerEmailChangedForModelReadDbalTest $event): void
    {
    }
}

#[DecisionModel(tags: ['customer'])]
final class CustomerContactByTagForModelReadDbalTest
{
    private string $email = '';

    #[Apply]
    public function registered(CustomerRegisteredForModelReadDbalTest $event): void
    {
        $this->email = $event->email;
    }

    #[Apply]
    public function emailChanged(CustomerEmailChangedForModelReadDbalTest $event): void
    {
        $this->email = $event->email;
    }

    public function email(): string
    {
        return $this->email;
    }
}

#[DecisionModel(aggregate: CustomerForModelReadDbalTest::class)]
final class CustomerContactByAggregateForModelReadDbalTest
{
    private string $email = '';

    #[Apply]
    public function registered(CustomerRegisteredForModelReadDbalTest $event): void
    {
        $this->email = $event->email;
    }

    #[Apply]
    public function emailChanged(CustomerEmailChangedForModelReadDbalTest $event): void
    {
        $this->email = $event->email;
    }

    public function email(): string
    {
        return $this->email;
    }
}

final class TransactionProbeForModelReadDbalTest
{
    public function __construct(private Connection $connection)
    {
    }

    public function isInsideATransaction(): bool
    {
        return $this->connection->isTransactionActive();
    }
}

final class OrderConfirmationsForModelReadDbalTest
{
    /** @var array<array{byTag: string, byAggregate: string, inTransaction: bool}> */
    public array $contactsRead = [];

    #[QueryHandler]
    public function contactOf(
        GetCustomerContactForModelReadDbalTest $query,
        CustomerContactByTagForModelReadDbalTest $byTag,
        CustomerContactByAggregateForModelReadDbalTest $byAggregate,
        #[Reference] TransactionProbeForModelReadDbalTest $transaction,
    ): array {
        return $this->read($byTag, $byAggregate, $transaction);
    }

    #[EventHandler]
    public function confirm(
        OrderPlacedForModelReadDbalTest $event,
        CustomerContactByTagForModelReadDbalTest $byTag,
        CustomerContactByAggregateForModelReadDbalTest $byAggregate,
        #[Reference] TransactionProbeForModelReadDbalTest $transaction,
    ): void {
        $this->contactsRead[] = $this->read($byTag, $byAggregate, $transaction);
    }

    #[WithoutDatabaseTransaction]
    #[CommandHandler]
    public function remind(
        SendReminderForModelReadDbalTest $command,
        CustomerContactByTagForModelReadDbalTest $byTag,
        CustomerContactByAggregateForModelReadDbalTest $byAggregate,
        #[Reference] TransactionProbeForModelReadDbalTest $transaction,
    ): void {
        $this->contactsRead[] = $this->read($byTag, $byAggregate, $transaction);
    }

    #[CommandHandler]
    public function remindInsideTransaction(
        SendReminderInsideTransactionForModelReadDbalTest $command,
        CustomerContactByTagForModelReadDbalTest $byTag,
        CustomerContactByAggregateForModelReadDbalTest $byAggregate,
        #[Reference] TransactionProbeForModelReadDbalTest $transaction,
    ): void {
        $this->contactsRead[] = $this->read($byTag, $byAggregate, $transaction);
    }

    #[WithoutDatabaseTransaction]
    #[CommandHandler]
    public function remindWhileEmailChanges(
        SendReminderWhileEmailChangesForModelReadDbalTest $command,
        CustomerContactByTagForModelReadDbalTest $byTag,
        CustomerContactByAggregateForModelReadDbalTest $byAggregate,
        #[Reference] TransactionProbeForModelReadDbalTest $transaction,
        CommandBus $commandBus,
    ): void {
        $commandBus->send(new ChangeCustomerEmailForModelReadDbalTest($command->customerId, $command->emailLandingMidRead));

        $this->contactsRead[] = $this->read($byTag, $byAggregate, $transaction);
    }

    /**
     * @return array{byTag: string, byAggregate: string, inTransaction: bool}
     */
    private function read(
        CustomerContactByTagForModelReadDbalTest $byTag,
        CustomerContactByAggregateForModelReadDbalTest $byAggregate,
        TransactionProbeForModelReadDbalTest $transaction,
    ): array {
        return [
            'byTag' => $byTag->email(),
            'byAggregate' => $byAggregate->email(),
            'inTransaction' => $transaction->isInsideATransaction(),
        ];
    }
}

final class CustomerEventsConverterForModelReadDbalTest
{
    #[Converter]
    public function fromRegistered(CustomerRegisteredForModelReadDbalTest $event): array
    {
        return ['customerId' => $event->customerId, 'email' => $event->email];
    }

    #[Converter]
    public function toRegistered(array $event): CustomerRegisteredForModelReadDbalTest
    {
        return new CustomerRegisteredForModelReadDbalTest($event['customerId'], $event['email']);
    }

    #[Converter]
    public function fromEmailChanged(CustomerEmailChangedForModelReadDbalTest $event): array
    {
        return ['customerId' => $event->customerId, 'email' => $event->email];
    }

    #[Converter]
    public function toEmailChanged(array $event): CustomerEmailChangedForModelReadDbalTest
    {
        return new CustomerEmailChangedForModelReadDbalTest($event['customerId'], $event['email']);
    }
}
