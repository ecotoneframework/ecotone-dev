<?php

declare(strict_types=1);

namespace Test\Ecotone\Dbal\Integration;

use Ecotone\Api\Attribute\Repository;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Lite\EcotoneLite;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Modelling\AggregateNotFoundException;
use Ecotone\Api\Modelling\StateStoredRepository;
use Test\Ecotone\Dbal\DbalMessagingTestCase;
use Test\Ecotone\Dbal\Fixture\DocumentStoreAggregate\Person;
use Test\Ecotone\Dbal\Fixture\DocumentStoreAggregate\PersonJsonConverter;
use Test\Ecotone\Dbal\Fixture\DocumentStoreAggregate\RegisterPerson;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class DocumentStoreAggregateTest extends DbalMessagingTestCase
{
    public function test_support_for_document_store_aggregate(): void
    {
        $ecotone = $this->bootstrapEcotone();

        $ecotone->sendCommand(new RegisterPerson(100, 'Johnny'));

        self::assertEquals(
            'Johnny',
            $ecotone->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 100])
        );
    }

    public function test_explicit_aggregate_config_for_document_store_aggregate(): void
    {
        $ecotone = $this->bootstrapFlowTesting(
            [Person::class, PersonJsonConverter::class],
            containerOrAvailableServices: [new PersonJsonConverter(), DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDocumentStore(enableDocumentStoreStateStoredRepository:true, documentStoreRelatedAggregates:[Person::class])],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ],
            pathToRootCatalog: __DIR__ . '/../../',
            addInMemoryStateStoredRepository: true,
        );

        $ecotone->sendCommand(new RegisterPerson(100, 'Johnny'));

        self::assertEquals(
            'Johnny',
            $ecotone->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 100])
        );
    }

    public function test_flow_test_given_the_connection_keeps_the_aggregate_in_the_document_store_repository(): void
    {
        $this->applicationWithDocumentStoreRepository(DbalConfiguration::createWithDefaults()->withDocumentStore(enableDocumentStoreStateStoredRepository: true))
            ->sendCommand(new RegisterPerson(100, 'Johnny'));

        self::assertEquals(
            'Johnny',
            $this->applicationWithDocumentStoreRepository(DbalConfiguration::createWithDefaults()->withDocumentStore(enableDocumentStoreStateStoredRepository: true))
                ->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 100])
        );
    }

    public function test_flow_test_given_the_connection_keeps_the_related_aggregate_in_the_document_store_repository(): void
    {
        $dbalConfiguration = DbalConfiguration::createWithDefaults()->withDocumentStore(enableDocumentStoreStateStoredRepository: true, documentStoreRelatedAggregates: [Person::class]);

        $this->applicationWithDocumentStoreRepository($dbalConfiguration)->sendCommand(new RegisterPerson(100, 'Johnny'));

        self::assertEquals(
            'Johnny',
            $this->applicationWithDocumentStoreRepository($dbalConfiguration)
                ->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 100])
        );
    }

    public function test_flow_test_without_a_configured_repository_keeps_the_aggregate_in_memory(): void
    {
        $this->applicationWithDocumentStoreRepository(DbalConfiguration::createWithDefaults())
            ->sendCommand(new RegisterPerson(100, 'Johnny'));

        $this->expectException(AggregateNotFoundException::class);

        $this->applicationWithDocumentStoreRepository(DbalConfiguration::createWithDefaults())
            ->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 100]);
    }

    public function test_document_store_repository_keeps_the_aggregates_another_repository_does_not_take(): void
    {
        $repositoryOfOtherAggregates = new #[Repository] class () implements StateStoredRepository {
            public function canHandle(string $aggregateClassName): bool
            {
                return false;
            }

            public function findBy(string $aggregateClassName, array $identifiers): ?object
            {
                return null;
            }

            public function save(array $identifiers, object $aggregate, array $metadata, ?int $versionBeforeHandling): void
            {
            }
        };
        $application = fn (): FlowTestSupport => EcotoneLite::bootstrapFlowTesting(
            [Person::class, PersonJsonConverter::class, $repositoryOfOtherAggregates::class],
            [new PersonJsonConverter(), $repositoryOfOtherAggregates, DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDocumentStore(enableDocumentStoreStateStoredRepository: true)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            addInMemoryStateStoredRepository: false,
        );

        $application()->sendCommand(new RegisterPerson(100, 'Johnny'));

        self::assertEquals(
            'Johnny',
            $application()->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 100])
        );
    }

    private function applicationWithDocumentStoreRepository(DbalConfiguration $dbalConfiguration): FlowTestSupport
    {
        return EcotoneLite::bootstrapFlowTesting(
            [Person::class, PersonJsonConverter::class],
            [new PersonJsonConverter(), DbalConnectionFactory::class => $this->getConnectionFactory()],
            extensionObjects: [$dbalConfiguration],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );
    }

    private function bootstrapEcotone(): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            containerOrAvailableServices: [new PersonJsonConverter(), DbalConnectionFactory::class => $this->getConnectionFactory()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE, ],
            pathToRootCatalog: __DIR__ . '/../../',
            addInMemoryStateStoredRepository: false,
            namespaces: ['Test\Ecotone\Dbal\Fixture\DocumentStoreAggregate', ],
        );
    }
}
