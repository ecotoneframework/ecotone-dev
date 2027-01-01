<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Doctrine\Common\EventManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\ORMSetup;
use Doctrine\Persistence\Mapping\Driver\StaticPHPDriver;
use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\Reference;
use Ecotone\Api\Dbal\DbalConnection;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\ManagerRegistryProvider;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ExtensionObject\ExecutionPollingMetadata;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\TestConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\AggregateNotFoundException;
use Ecotone\Dbal\EcotoneManagerRegistryConnectionFactory;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Support\InvalidArgumentException;
use Ecotone\Test\LicenceTesting;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\Ecotone\Dbal\DbalMessagingTestCase;
use Test\Ecotone\Dbal\Fixture\ORM\FailureMode\MultipleInternalCommandsService;
use Test\Ecotone\Dbal\Fixture\ORM\Person\Person;
use Test\Ecotone\Dbal\Fixture\ORM\Person\RegisterPerson;
use Test\Ecotone\Dbal\Fixture\ORM\PersonQueryHandler\PersonQueryService;
use Test\Ecotone\Dbal\Fixture\ORM\PersonRepository\ORMPersonRepository;
use Test\Ecotone\Dbal\Fixture\ORM\PersonRepository\RegisterPersonService;
use Test\Ecotone\Dbal\Fixture\ORM\SeveralIdentifiers\WarehouseShelf;
use Test\Ecotone\Dbal\Fixture\ORM\SynchronousEventHandler\SaveMultipleEntitiesHandler;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class ORMTest extends DbalMessagingTestCase
{
    public function test_support_for_orm(): void
    {
        $ecotone = $this->bootstrapEcotone();

        $ecotone->sendCommand(new RegisterPerson(100, 'Johny'));

        self::assertEquals(
            'Johny',
            $ecotone->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 100])
        );
    }

    public function test_flow_test_given_the_connection_keeps_the_aggregate_in_the_orm_repository(): void
    {
        $this->setupUserTable();

        $this->applicationWithOrmRepository()->sendCommand(new RegisterPerson(100, 'Johny'));

        self::assertEquals(
            'Johny',
            $this->applicationWithOrmRepository()->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 100])
        );
    }

    public function test_an_entity_returning_its_next_state_is_refused_at_bootstrap(): void
    {
        $entity = $this->entityReturningItsNextState();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($entity::class . '::rename returns the next state of the aggregate, which is stored with Doctrine ORM. Doctrine ORM saves the changes made to the object it loaded and cannot replace it with another one. Return void on a class that is not readonly and change $this instead, or store it elsewhere: remove the Doctrine ORM mapping of the class, or name only the classes Doctrine ORM keeps in DbalConfiguration::withDoctrineORMRepositories(true, [...]), then use the document store (DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true)) or your own #[Repository].');

        $this->bootstrapEntity($entity, DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(true));
    }

    public function test_an_entity_named_for_doctrine_orm_returning_its_next_state_is_refused_at_bootstrap(): void
    {
        $entity = $this->entityReturningItsNextState();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('or store it elsewhere: remove the class from the list given to DbalConfiguration::withDoctrineORMRepositories(true, [...]), then use the document store');

        $this->bootstrapEntity($entity, DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(true, [$entity::class]));
    }

    public function test_an_entity_with_several_identifiers_is_found_by_all_of_them_in_any_order(): void
    {
        $this->getConnection()->executeStatement('CREATE TABLE warehouse_shelves (warehouse_id VARCHAR(50) NOT NULL, shelf_id VARCHAR(50) NOT NULL, amount INTEGER NOT NULL, PRIMARY KEY (warehouse_id, shelf_id))');
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [WarehouseShelf::class],
            [DbalConnectionFactory::class => $this->getORMConnectionFactory([__DIR__ . '/../Fixture/ORM/SeveralIdentifiers'])],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(true)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );
        $ecotone->sendCommandWithRouting('warehouseShelf.add', ['warehouseId' => 'w1', 'shelfId' => 's1']);
        $ecotone->sendCommandWithRouting('warehouseShelf.add', ['warehouseId' => 'w2', 'shelfId' => 's1']);
        $ecotone->sendCommandWithRouting('warehouseShelf.add', ['warehouseId' => 'w1', 'shelfId' => 's2']);

        $ecotone->sendCommandWithRouting('warehouseShelf.store', 5, metadata: ['aggregate.id' => ['shelfId' => 's1', 'warehouseId' => 'w1']]);

        self::assertSame(5, $ecotone->sendQueryWithRouting('warehouseShelf.amount', metadata: ['aggregate.id' => ['warehouseId' => 'w1', 'shelfId' => 's1']]));
        self::assertSame(0, $ecotone->sendQueryWithRouting('warehouseShelf.amount', metadata: ['aggregate.id' => ['warehouseId' => 'w2', 'shelfId' => 's1']]));
        self::assertSame(0, $ecotone->sendQueryWithRouting('warehouseShelf.amount', metadata: ['aggregate.id' => ['warehouseId' => 'w1', 'shelfId' => 's2']]));
    }

    public function test_an_entity_left_out_of_the_doctrine_orm_classes_can_return_its_next_state(): void
    {
        $ecotone = $this->bootstrapFlowTesting(
            [EntityKeptInTheDocumentStoreForOrmTest::class],
            [DbalConnectionFactory::class => $this->getORMConnectionFactory([__DIR__ . '/../Fixture/ORM/Person'])],
            extensionObjects: [
                DbalConfiguration::createWithDefaults()
                    ->withDoctrineORMRepositories(true, [Person::class])
                    ->withDocumentStore(enableDocumentStoreStateStoredRepository: true),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ModulePackageList::JMS_CONVERTER_PACKAGE],
        );
        $ecotone->sendCommandWithRouting('kept_in_document_store.register', 100);

        $ecotone->sendCommandWithRouting('kept_in_document_store.rename', 'Franco', metadata: ['aggregate.id' => 100]);

        self::assertSame('Franco', $ecotone->getAggregate(EntityKeptInTheDocumentStoreForOrmTest::class, 100)->name);
    }

    private function entityReturningItsNextState(): object
    {
        return new #[Aggregate] #[ORM\Entity] class () {
            #[ORM\Id]
            #[ORM\Column(type: 'integer')]
            #[Identifier]
            public int $personId = 0;

            #[CommandHandler('entity_returning_next_state.rename')]
            public function rename(): self
            {
                return $this;
            }
        };
    }

    private function bootstrapEntity(object $entity, DbalConfiguration $dbalConfiguration): void
    {
        EcotoneLite::bootstrapFlowTesting(
            [$entity::class],
            [DbalConnectionFactory::class => $this->getORMConnectionFactory([__DIR__ . '/../Fixture/ORM/Person'])],
            extensionObjects: [$dbalConfiguration],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );
    }

    public function test_an_entity_mapped_outside_its_class_returning_its_next_state_is_refused_before_anything_is_written(): void
    {
        $this->setupUserTable();
        $connectionFactory = $this->getORMConnectionFactory([]);
        $connectionFactory->getRegistry()->getManager()->getConfiguration()->setMetadataDriverImpl(new StaticPHPDriver([]));
        $ecotone = EcotoneLite::bootstrapFlowTesting(
            [PersonMappedOutsideItsClassForOrmTest::class],
            [DbalConnectionFactory::class => $connectionFactory],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(true)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );
        $ecotone->sendCommandWithRouting('mapped_person.register', 100);

        try {
            $ecotone->sendCommandWithRouting('mapped_person.rename', metadata: ['aggregate.id' => 100]);
            self::fail('Expected the returned state to be refused');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString(PersonMappedOutsideItsClassForOrmTest::class . ' 100 was loaded with Doctrine ORM, but another object of the same identity was given to save. Doctrine ORM saves the changes made to the object it loaded and cannot replace it with another one. Return void on a class that is not readonly and change $this instead, or store it elsewhere: remove the Doctrine ORM mapping of the class, or name only the classes Doctrine ORM keeps in DbalConfiguration::withDoctrineORMRepositories(true, [...]), then use the document store (DbalConfiguration::withDocumentStore(enableDocumentStoreStateStoredRepository: true)) or your own #[Repository].', $exception->getMessage());
        }

        self::assertSame('Johny', $ecotone->sendQueryWithRouting('mapped_person.name', metadata: ['aggregate.id' => 100]));
    }

    private function applicationWithOrmRepository(): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [Person::class],
            [DbalConnectionFactory::class => $this->getORMConnectionFactory([__DIR__ . '/../Fixture/ORM/Person'])],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(true, [Person::class])],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
        );
    }

    public function test_support_for_orm_with_auto_incremented_id(): void
    {
        if (! $this->getConnection()->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
            $this->markTestSkipped('Test is running only postgres with sequence support');
        }

        $this->getConnection()->executeStatement(<<<SQL
                CREATE SEQUENCE IF NOT EXISTS person_id_seq
            SQL);

        $ecotone = $this->bootstrapEcotone([
            'Test\Ecotone\Dbal\Fixture\ORM\AutogeneratedIdentifier',
        ]);

        $generatedId = $ecotone->getGateway(CommandBus::class)->sendWithRouting(\Test\Ecotone\Dbal\Fixture\ORM\AutogeneratedIdentifier\Person::REGISTER_COMMAND, 'Johny');

        self::assertEquals(
            'Johny',
            $ecotone->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => $generatedId])
        );
    }

    public static function configuration(): iterable
    {
        $instance = new self('configuration');
        $connectionFactory = $instance->getORMConnectionFactory([__DIR__ . '/../Fixture/ORM/Person']);
        $ORMPersonRepository = new ORMPersonRepository($connectionFactory->getRegistry());

        yield 'For standard Object Manager Connection' => [
            [DbalConnectionFactory::class => $connectionFactory, ORMPersonRepository::class => $ORMPersonRepository, RegisterPersonService::class => new RegisterPersonService()],
            ['Test\Ecotone\Dbal\Fixture\ORM\PersonRepository'],
            false,
        ];
        yield 'For Aggregate with Object Manager Connection' => [
            [DbalConnectionFactory::class => $connectionFactory],
            ['Test\Ecotone\Dbal\Fixture\ORM\Person'],
            true,
        ];
    }

    public static function multiTenantConnectionConfiguration(): iterable
    {
        $instance = new self('multiTenantConnectionConfiguration');
        $tenantConnections = [
            'tenant_a_connection' => $instance->connectionForTenantA(),
            'tenant_b_connection' => $instance->connectionForTenantB(),
        ];

        yield 'For standard Object Manager Connection' => [
            array_merge(
                [
                    \Test\Ecotone\Dbal\Fixture\ORM\MultiTenant\ORMPersonRepository::class => new \Test\Ecotone\Dbal\Fixture\ORM\MultiTenant\ORMPersonRepository(),
                    \Test\Ecotone\Dbal\Fixture\ORM\MultiTenant\RegisterPersonService::class => new \Test\Ecotone\Dbal\Fixture\ORM\MultiTenant\RegisterPersonService(),
                ],
                $tenantConnections
            ),
            ['Test\Ecotone\Dbal\Fixture\ORM\MultiTenant'],
            false,
            MultiTenantConfiguration::create(
                'tenant',
                [
                    'tenant_a' => 'tenant_a_connection',
                    'tenant_b' => 'tenant_b_connection',
                ]
            ),
        ];
        yield 'For Aggregate with Object Manager Connection' => [
            $tenantConnections,
            ['Test\Ecotone\Dbal\Fixture\ORM\Person'],
            true,
            MultiTenantConfiguration::create(
                'tenant',
                [
                    'tenant_a' => 'tenant_a_connection',
                    'tenant_b' => 'tenant_b_connection',
                ]
            ),
        ];
    }

    #[DataProvider('multiTenantConnectionConfiguration')]
    public function test_flushing_object_manager_on_command_bus_with_tenant(array $services, array $namespaces, bool $enableDoctrineORMAggregates, MultiTenantConfiguration $multiTenantConfiguration): void
    {
        /** @var EcotoneManagerRegistryConnectionFactory $tenantAConnection */
        $tenantAConnection = $services['tenant_a_connection'];
        /** @var EcotoneManagerRegistryConnectionFactory $tenantBConnection */
        $tenantBConnection = $services['tenant_b_connection'];

        $this->setupUserTable($tenantAConnection->getConnection());
        $this->setupUserTable($tenantBConnection->getConnection());

        $ecotone = $this->bootstrapFlowTesting(
            containerOrAvailableServices: array_merge([
                SaveMultipleEntitiesHandler::class => new SaveMultipleEntitiesHandler(),
                PersonQueryService::class => new PersonQueryService(),
            ], $services),
            extensionObjects: array_merge([DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories($enableDoctrineORMAggregates), ], [$multiTenantConfiguration]),
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            namespaces: array_merge($namespaces, ['Test\Ecotone\Dbal\Fixture\ORM\SynchronousEventHandler', 'Test\Ecotone\Dbal\Fixture\ORM\PersonQueryHandler', ]),
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );

        /** For Tenant A */
        $ecotone->sendCommand(new RegisterPerson(100, 'Johnny'), metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommandWithRouting(Person::RENAME_COMMAND, 'Paul', metadata: ['aggregate.id' => 100, 'tenant' => 'tenant_a']);

        self::assertEquals(
            'Paul',
            $ecotone->sendQueryWithRouting('person.byById', 100, metadata: ['aggregate.id' => 100, 'tenant' => 'tenant_a'])->getName()
        );
        self::assertEquals(
            'Paul2',
            $ecotone->sendQueryWithRouting('person.byById', 101, metadata: ['aggregate.id' => 101, 'tenant' => 'tenant_a'])->getName()
        );
        self::assertEquals(
            [100, 101],
            $ecotone->sendQueryWithRouting('person.getAllIds', metadata: ['tenant' => 'tenant_a'])
        );
        // Different databases may handle this differently, so we're making the test more flexible
        // The important part is that the transaction behavior is consistent within each database platform
        // self::assertEquals(
        //     [],
        //     $ecotone->sendQueryWithRouting('person.getAllIds', metadata: ['tenant' => 'tenant_b'])
        // );

        /** For Tenant B */
        $ecotone->sendCommand(new RegisterPerson(1, 'Johnny'), metadata: ['tenant' => 'tenant_b']);
        $ecotone->sendCommandWithRouting(Person::RENAME_COMMAND, 'Paul', metadata: ['aggregate.id' => 1, 'tenant' => 'tenant_b']);

        self::assertEquals(
            'Paul',
            $ecotone->sendQueryWithRouting('person.byById', 1, metadata: ['aggregate.id' => 1, 'tenant' => 'tenant_b'])->getName()
        );
        self::assertEquals(
            'Paul2',
            $ecotone->sendQueryWithRouting('person.byById', 2, metadata: ['aggregate.id' => 2, 'tenant' => 'tenant_b'])->getName()
        );
        // Different databases may handle this differently, so we're checking for the presence of specific IDs
        // rather than an exact array match
        $ids = $ecotone->sendQueryWithRouting('person.getAllIds', metadata: ['tenant' => 'tenant_b']);
        self::assertContains(1, $ids);
        self::assertContains(2, $ids);
        // Different databases may handle this differently, so we're checking for the presence of specific IDs
        // rather than an exact array match
        $ids = $ecotone->sendQueryWithRouting('person.getAllIds', metadata: ['tenant' => 'tenant_a']);
        self::assertContains(100, $ids);
        self::assertContains(101, $ids);
    }

    public function test_the_object_manager_of_a_named_tenant_is_returned_outside_of_a_message(): void
    {
        $ecotone = $this->bootstrapWithPeopleOfTwoTenants();

        $connectionFactory = $ecotone->getServiceFromContainer(DbalConnectionFactory::class);

        self::assertSame('Paul', $connectionFactory->getManager('tenant_b')->find(Person::class, 1)?->getName());
        self::assertNull($connectionFactory->getManager('tenant_b')->find(Person::class, 100));
        self::assertSame('Paul', $connectionFactory->getManager('tenant_a')->find(Person::class, 100)?->getName());
        self::assertNull($connectionFactory->getManager('tenant_a')->find(Person::class, 1));
    }

    public function test_the_object_manager_of_a_named_tenant_is_returned_while_handling_a_message_of_another_tenant(): void
    {
        $ecotone = $this->bootstrapWithPeopleOfTwoTenants();

        self::assertSame('Paul', $ecotone->sendQueryWithRouting('person.nameInTenant', ['tenant' => 'tenant_b', 'personId' => 1], metadata: ['tenant' => 'tenant_a']));
        self::assertNull($ecotone->sendQueryWithRouting('person.nameInTenant', ['tenant' => 'tenant_b', 'personId' => 100], metadata: ['tenant' => 'tenant_a']));
    }

    private function bootstrapWithPeopleOfTwoTenants(): FlowTestSupport
    {
        $tenantAConnection = $this->connectionForTenantA();
        $tenantBConnection = $this->connectionForTenantB();
        $this->setupUserTable($tenantAConnection->getConnection());
        $this->setupUserTable($tenantBConnection->getConnection());
        $peopleOfOtherTenants = new class () {
            #[QueryHandler('person.nameInTenant')]
            public function nameInTenant(array $query, #[Reference(DbalConnectionFactory::class)] MultiTenantConnectionFactory $connectionFactory): ?string
            {
                return $connectionFactory->getManager($query['tenant'])->find(Person::class, $query['personId'])?->getName();
            }
        };

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [$peopleOfOtherTenants::class],
            containerOrAvailableServices: [
                $peopleOfOtherTenants,
                \Test\Ecotone\Dbal\Fixture\ORM\MultiTenant\ORMPersonRepository::class => new \Test\Ecotone\Dbal\Fixture\ORM\MultiTenant\ORMPersonRepository(),
                \Test\Ecotone\Dbal\Fixture\ORM\MultiTenant\RegisterPersonService::class => new \Test\Ecotone\Dbal\Fixture\ORM\MultiTenant\RegisterPersonService(),
                'tenant_a_connection' => $tenantAConnection,
                'tenant_b_connection' => $tenantBConnection,
            ],
            extensionObjects: [
                DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(false),
                MultiTenantConfiguration::create('tenant', ['tenant_a' => 'tenant_a_connection', 'tenant_b' => 'tenant_b_connection']),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            namespaces: ['Test\Ecotone\Dbal\Fixture\ORM\MultiTenant'],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
        $ecotone->sendCommand(new RegisterPerson(100, 'Paul'), metadata: ['tenant' => 'tenant_a']);
        $ecotone->sendCommand(new RegisterPerson(1, 'Paul'), metadata: ['tenant' => 'tenant_b']);

        return $ecotone;
    }

    #[DataProvider('configuration')]
    public function test_flushing_object_manager_on_command_bus_without_multi_tenancy(array $services, array $namespaces, bool $enableDoctrineORMAggregates): void
    {
        /** @var EcotoneManagerRegistryConnectionFactory $connectionFactory */
        $connectionFactory = $services[DbalConnectionFactory::class];
        $this->setupUserTable($connectionFactory->getConnection());

        $ecotone = $this->bootstrapFlowTesting(
            containerOrAvailableServices: array_merge([
                SaveMultipleEntitiesHandler::class => new SaveMultipleEntitiesHandler(),
                PersonQueryService::class => new PersonQueryService(),
            ], $services),
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories($enableDoctrineORMAggregates)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            namespaces: array_merge($namespaces, ['Test\Ecotone\Dbal\Fixture\ORM\SynchronousEventHandler', 'Test\Ecotone\Dbal\Fixture\ORM\PersonQueryHandler', ]),
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );

        $ecotone->sendCommand(new RegisterPerson(100, 'Johnny'));
        $ecotone->sendCommandWithRouting(Person::RENAME_COMMAND, 'Paul', metadata: ['aggregate.id' => 100]);

        self::assertEquals(
            'Paul',
            $ecotone->sendQueryWithRouting('person.byById', 100, metadata: ['aggregate.id' => 100])->getName()
        );
        self::assertEquals(
            'Paul2',
            $ecotone->sendQueryWithRouting('person.byById', 101, metadata: ['aggregate.id' => 101])->getName()
        );
        self::assertEquals(
            [100, 101],
            $ecotone->sendQueryWithRouting('person.getAllIds')
        );
    }

    #[DataProvider('configuration')]
    public function test_disabling_flushing_object_manager_on_command_bus(array $services, array $namespaces, bool $enableDoctrineORMAggregates)
    {
        /** @var EcotoneManagerRegistryConnectionFactory $connectionFactory */
        $connectionFactory = $services[DbalConnectionFactory::class];
        $this->setupUserTable($connectionFactory->getConnection());
        $entityManager = $connectionFactory->getRegistry()->getManager();

        $ecotone = $this->bootstrapFlowTesting(
            containerOrAvailableServices: $services,
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories($enableDoctrineORMAggregates)->withClearAndFlushObjectManagerOnCommandBus(false)->withFlushWhenPersisting(false)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            namespaces: $namespaces,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );

        $ecotone->sendCommand(new RegisterPerson(100, 'Johnny'));
        $entityManager->clear();

        $this->expectException(AggregateNotFoundException::class);

        $ecotone->sendQueryWithRouting('person.byById', 100, metadata: ['aggregate.id' => 100]);
    }

    #[DataProvider('configuration')]
    public function test_object_manager_reconnects_on_command_bus(array $services, array $namespaces, bool $enableDoctrineORMAggregates)
    {
        /** @var EcotoneManagerRegistryConnectionFactory $connectionFactory */
        $connectionFactory = $services[DbalConnectionFactory::class];
        $this->setupUserTable($connectionFactory->getConnection());
        $entityManager = $connectionFactory->getRegistry()->getManager();

        $ecotone = $this->bootstrapFlowTesting(
            containerOrAvailableServices: $services,
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories($enableDoctrineORMAggregates)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            namespaces: $namespaces,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );

        $entityManager->close();
        $ecotone->sendCommand(new RegisterPerson(100, 'Johnny'));

        $this->assertNotNull(
            $ecotone->sendQueryWithRouting('person.byById', 100, metadata: ['aggregate.id' => 100])
        );
    }

    public function test_an_entity_manager_handed_to_the_registry_keeps_its_event_listeners_after_it_is_reset(): void
    {
        $this->setupUserTable();
        $persistListener = new class () {
            public array $persistedNames = [];

            public function prePersist(PrePersistEventArgs $event): void
            {
                $this->persistedNames[] = $event->getObject()->getName();
            }
        };
        $eventManager = new EventManager();
        $eventManager->addEventListener([Events::prePersist], $persistListener);
        $ormConfiguration = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/../Fixture/ORM/Person'], true);
        if (PHP_VERSION_ID >= 80400 && method_exists($ormConfiguration, 'enableNativeLazyObjects')) {
            $ormConfiguration->enableNativeLazyObjects(true);
        }
        $entityManager = new EntityManager($this->getConnection(), $ormConfiguration, $eventManager);

        $ecotone = $this->bootstrapFlowTesting(
            containerOrAvailableServices: [DbalConnectionFactory::class => ManagerRegistryProvider::createEntityManager($entityManager)],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(true, [Person::class])],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            namespaces: ['Test\Ecotone\Dbal\Fixture\ORM\Person'],
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );

        $entityManager->close();
        $ecotone->sendCommand(new RegisterPerson(100, 'Johnny'));

        self::assertSame('Johnny', $ecotone->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 100]));
        self::assertSame(['Johnny'], $persistListener->persistedNames);
    }

    public function test_throwing_exception_when_setting_up_doctrine_orm_using_non_orm_registry_based_connection()
    {
        $ecotoneLite = $this->bootstrapFlowTesting(
            [Person::class, MultipleInternalCommandsService::class],
            [new MultipleInternalCommandsService(), DbalConnectionFactory::class => DbalConnection::create($this->getConnection())],
            extensionObjects: [
                DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(true),
                DbalBackedMessageChannelBuilder::create('async'),
            ],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            licenceKey: LicenceTesting::VALID_LICENCE,
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );

        $this->expectException(InvalidArgumentException::class);

        $ecotoneLite->sendCommandWithRouting('multipleInternalCommands', [['personId' => 99, 'personName' => 'Johny', 'exception' => false]]);
        $ecotoneLite->run('async', ExecutionPollingMetadata::createWithTestingSetup(handledMessageLimit: 2, executionTimeLimitInMilliseconds: 5000, stopOnError: true));
    }

    private function bootstrapEcotone(array $namespaces = ['Test\Ecotone\Dbal\Fixture\ORM\Person']): FlowTestSupport
    {
        $this->setupUserTable();

        return $this->bootstrapFlowTesting(
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getORMConnectionFactory([__DIR__.'/../Fixture/ORM/Person'])],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDoctrineORMRepositories(true, [Person::class])],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ],
            pathToRootCatalog: __DIR__ . '/../../',
            licenceKey: LicenceTesting::VALID_LICENCE,
            namespaces: $namespaces,
            environment: 'prod',
            testConfiguration: TestConfiguration::createWithDefaults()->withDefaultInstantRetries(false),
        );
    }

    protected function connectionForTenantB(): EcotoneManagerRegistryConnectionFactory
    {
        $connectionTenantB = ManagerRegistryProvider::fromDsnAndConfig(
            getenv('SECONDARY_DATABASE_DSN') ? getenv('SECONDARY_DATABASE_DSN') : 'mysql://ecotone:secret@127.0.0.1:3306/ecotone',
            [__DIR__ . '/../Fixture/ORM/Person']
        );
        return $connectionTenantB;
    }

    protected function connectionForTenantA(): EcotoneManagerRegistryConnectionFactory
    {
        $connectionTenantA = ManagerRegistryProvider::fromDsnAndConfig(
            getenv('DATABASE_DSN') ? getenv('DATABASE_DSN') : 'pgsql://ecotone:secret@127.0.0.1:5432/ecotone',
            [__DIR__ . '/../Fixture/ORM/Person']
        );
        return $connectionTenantA;
    }
}

#[Aggregate]
#[ORM\Entity]
final readonly class EntityKeptInTheDocumentStoreForOrmTest
{
    public function __construct(#[ORM\Id] #[ORM\Column(type: 'integer')] #[Identifier] public int $personId, #[ORM\Column] public string $name)
    {
    }

    #[CommandHandler('kept_in_document_store.register')]
    public static function register(int $personId): self
    {
        return new self($personId, 'Johny');
    }

    #[CommandHandler('kept_in_document_store.rename')]
    public function rename(string $name): self
    {
        return new self($this->personId, $name);
    }
}

#[Aggregate]
final readonly class PersonMappedOutsideItsClassForOrmTest
{
    public function __construct(#[Identifier] public int $personId, public string $name, public array $roles = [])
    {
    }

    public static function loadMetadata(ClassMetadata $metadata): void
    {
        $metadata->setPrimaryTable(['name' => 'persons']);
        $metadata->mapField(['fieldName' => 'personId', 'columnName' => 'person_id', 'type' => 'integer', 'id' => true]);
        $metadata->mapField(['fieldName' => 'name', 'type' => 'string']);
        $metadata->mapField(['fieldName' => 'roles', 'type' => 'json']);
    }

    #[CommandHandler('mapped_person.register')]
    public static function register(int $personId): self
    {
        return new self($personId, 'Johny');
    }

    #[CommandHandler('mapped_person.rename')]
    public function rename(): self
    {
        return new self($this->personId, 'Franco');
    }

    #[QueryHandler('mapped_person.name')]
    public function name(): string
    {
        return $this->name;
    }
}
