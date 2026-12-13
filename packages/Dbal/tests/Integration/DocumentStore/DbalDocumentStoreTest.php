<?php

namespace Test\Ecotone\Dbal\Integration\DocumentStore;

use Ecotone\Api\Attribute\Aggregate;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\Identifier;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Dbal\DbalConnectionFactory;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Lite\Test\FlowTestSupport;
use Ecotone\Api\Messaging\InMemoryDocumentStore;
use Ecotone\Api\Modelling\AggregateNotFoundException;
use Ecotone\Dbal\DocumentStore\DbalDocumentStore;
use Ecotone\Messaging\Store\Document\DocumentException;

use function json_decode;
use function json_encode;

use stdClass;
use Test\Ecotone\Dbal\DbalMessagingTestCase;

/**
 * @internal
 */
/**
 * licence Apache-2.0
 * @internal
 */
final class DbalDocumentStoreTest extends DbalMessagingTestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->cleanUpTables();
    }

    public function tearDown(): void
    {
        parent::tearDown();
        $this->cleanUpTables();
    }

    public function test_adding_document_to_collection()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $documentStore->addDocument('users', '123', '{"name":"Johny"}');

        $this->assertJsons('{"name":"Johny"}', $documentStore->getDocument('users', '123'));
        $this->assertEquals(1, $documentStore->countDocuments('users'));
    }

    public function test_finding_document_to_collection()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertNull($documentStore->findDocument('users', '123'));

        $documentStore->addDocument('users', '123', '{"name":"Johny"}');

        $this->assertJsons('{"name":"Johny"}', $documentStore->findDocument('users', '123'));
    }

    public function test_updating_document()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $documentStore->addDocument('users', '123', '{"name":"Johny"}');
        $documentStore->updateDocument('users', '123', '{"name":"Franco"}', expectedVersion: 1);

        $this->assertJsons('{"name":"Franco"}', $documentStore->getDocument('users', '123'));
    }

    public function test_updating_document_with_same_content()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $documentStore->addDocument('users', '123', '{"name":"Johny"}');
        $documentStore->updateDocument('users', '123', '{"name":"Johny"}', expectedVersion: 1);

        $this->assertJsons('{"name":"Johny"}', $documentStore->getDocument('users', '123'));
    }

    public function test_adding_document_as_object_should_return_object()
    {
        $converter = new #[\Ecotone\Api\Attribute\MediaTypeConverter] class () implements \Ecotone\Messaging\Conversion\Converter {
            public function convert($source, \Ecotone\Messaging\Handler\Type $sourceType, \Ecotone\Api\ExtensionObject\MediaType $sourceMediaType, \Ecotone\Messaging\Handler\Type $targetType, \Ecotone\Api\ExtensionObject\MediaType $targetMediaType)
            {
                if ($sourceMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationXPHP())) {
                    return '{"name":"johny"}';
                }

                return new stdClass();
            }

            public function matches(\Ecotone\Messaging\Handler\Type $sourceType, \Ecotone\Api\ExtensionObject\MediaType $sourceMediaType, \Ecotone\Messaging\Handler\Type $targetType, \Ecotone\Api\ExtensionObject\MediaType $targetMediaType): bool
            {
                return ($sourceType->toString() === 'stdClass'
                        && $targetMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationJson()))
                    || ($sourceMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationJson())
                        && $targetType->toString() === 'stdClass');
            }
        };

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [get_class($converter)],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), $converter],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../..',
            namespaces: [],
            environment: 'prod',
        );
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $documentStore->addDocument('users', '123', new stdClass());

        $this->assertEquals(new stdClass(), $documentStore->getDocument('users', '123'));
    }

    public function test_adding_document_as_collection_of_objects_should_return_object()
    {
        $converter = new #[\Ecotone\Api\Attribute\MediaTypeConverter] class () implements \Ecotone\Messaging\Conversion\Converter {
            public function convert($source, \Ecotone\Messaging\Handler\Type $sourceType, \Ecotone\Api\ExtensionObject\MediaType $sourceMediaType, \Ecotone\Messaging\Handler\Type $targetType, \Ecotone\Api\ExtensionObject\MediaType $targetMediaType)
            {
                if ($sourceMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationXPHP())) {
                    return '[{"name":"johny"},{"name":"franco"}]';
                }

                return [new stdClass(), new stdClass()];
            }

            public function matches(\Ecotone\Messaging\Handler\Type $sourceType, \Ecotone\Api\ExtensionObject\MediaType $sourceMediaType, \Ecotone\Messaging\Handler\Type $targetType, \Ecotone\Api\ExtensionObject\MediaType $targetMediaType): bool
            {
                return ($sourceType->toString() === 'array<stdClass>'
                        && $targetMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationJson()))
                    || ($sourceMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationJson())
                        && $targetType->toString() === 'array<stdClass>');
            }
        };

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [get_class($converter)],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), $converter],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../..',
            namespaces: [],
            environment: 'prod',
        );
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $document = [new stdClass(), new stdClass()];

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $documentStore->addDocument('users', '123', $document);

        $this->assertEquals([$document], $documentStore->getAllDocuments('users'));
    }

    public function test_adding_document_as_array_should_return_array()
    {
        $converter = new #[\Ecotone\Api\Attribute\MediaTypeConverter] class () implements \Ecotone\Messaging\Conversion\Converter {
            public function convert($source, \Ecotone\Messaging\Handler\Type $sourceType, \Ecotone\Api\ExtensionObject\MediaType $sourceMediaType, \Ecotone\Messaging\Handler\Type $targetType, \Ecotone\Api\ExtensionObject\MediaType $targetMediaType)
            {
                if ($sourceMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationXPHP())) {
                    return '[1,2,5]';
                }

                return [1, 2, 5];
            }

            public function matches(\Ecotone\Messaging\Handler\Type $sourceType, \Ecotone\Api\ExtensionObject\MediaType $sourceMediaType, \Ecotone\Messaging\Handler\Type $targetType, \Ecotone\Api\ExtensionObject\MediaType $targetMediaType): bool
            {
                return ($sourceType->isIterable() && ! $sourceType->isClassOrInterface()
                        && $targetMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationJson()))
                    || ($sourceMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationJson())
                        && $targetType->isIterable() && ! $targetType->isClassOrInterface());
            }
        };

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [get_class($converter)],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), $converter],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../..',
            namespaces: [],
            environment: 'prod',
        );
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $document = [1, 2, 5];

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $documentStore->addDocument('users', '123', $document);

        $this->assertEquals($document, $documentStore->getDocument('users', '123'));
    }

    public function test_adding_non_json_document_should_fail()
    {
        if ($this->isUsingSqlite()) {
            $this->markTestSkipped('SQLite does not validate JSON at the database level');
        }

        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $this->expectException(DocumentException::class);

        $documentStore->addDocument('users', '123', '{"name":');
    }

    public function test_deleting_document()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $documentStore->addDocument('users', '123', '{"name":"Johny"}');
        $documentStore->addDocument('companies', '123', '{"name":"Document Stores, INC."}');

        $this->assertEquals(1, $documentStore->countDocuments('users'));
        $this->assertEquals(1, $documentStore->countDocuments('companies'));

        $documentStore->deleteDocument('users', '123');

        $this->assertEquals(0, $documentStore->countDocuments('users'));
        $this->assertEquals(1, $documentStore->countDocuments('companies'));
    }

    public function test_deleting_non_existing_document()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $documentStore->deleteDocument('users', '123');

        $this->assertEquals(0, $documentStore->countDocuments('users'));
    }

    public function test_throwing_exception_if_looking_for_non_existing_document()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->expectException(DocumentException::class);

        $documentStore->getDocument('users', '123');
    }

    public function test_throwing_exception_if_looking_for_previously_existing_document()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $documentStore->addDocument('users', '123', '{"name":"Johny"}');
        $documentStore->deleteDocument('users', '123');

        $this->expectException(DocumentException::class);

        $documentStore->getDocument('users', '123');
    }

    public function test_dropping_collection()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);
        $documentStore->addDocument('users', '123', '{"name":"Johny"}');
        $documentStore->addDocument('users', '124', '{"name":"Johny"}');
        $documentStore->addDocument('companies', '123', '{"name":"Document Stores, INC."}');
        $documentStore->addDocument('companies', '124', '{"name":"Document Stores, INC."}');

        $documentStore->dropCollection('users');

        $this->assertEquals(0, $documentStore->countDocuments('users'));
        $this->assertEquals(2, $documentStore->countDocuments('companies'));
    }

    public function test_retrieving_whole_collection()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertEquals([], $documentStore->getAllDocuments('users'));

        $documentStore->addDocument('users', '123', '{"name":"Johny"}');
        $documentStore->addDocument('users', '124', '{"name":"Franco"}');

        $this->assertEquals([
            '{"name":"Johny"}',
            '{"name":"Franco"}',
        ], array_map(fn (string $document) => json_encode(json_decode($document, true)), $documentStore->getAllDocuments('users')));
    }

    public function test_retrieving_whole_collection_of_objects()
    {
        $converter = new #[\Ecotone\Api\Attribute\MediaTypeConverter] class () implements \Ecotone\Messaging\Conversion\Converter {
            public function convert($source, \Ecotone\Messaging\Handler\Type $sourceType, \Ecotone\Api\ExtensionObject\MediaType $sourceMediaType, \Ecotone\Messaging\Handler\Type $targetType, \Ecotone\Api\ExtensionObject\MediaType $targetMediaType)
            {
                if ($sourceMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationXPHP())) {
                    return '{"name":"johny"}';
                }

                return new stdClass();
            }

            public function matches(\Ecotone\Messaging\Handler\Type $sourceType, \Ecotone\Api\ExtensionObject\MediaType $sourceMediaType, \Ecotone\Messaging\Handler\Type $targetType, \Ecotone\Api\ExtensionObject\MediaType $targetMediaType): bool
            {
                return ($sourceType->toString() === 'stdClass'
                        && $targetMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationJson()))
                    || ($sourceMediaType->isCompatibleWith(\Ecotone\Api\ExtensionObject\MediaType::createApplicationJson())
                        && $targetType->toString() === 'stdClass');
            }
        };

        $ecotone = $this->bootstrapFlowTesting(
            classesToResolve: [get_class($converter)],
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), $converter],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../..',
            namespaces: [],
            environment: 'prod',
        );
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $documentStore->addDocument('users', '123', new stdClass());
        $documentStore->addDocument('users', '124', new stdClass());

        $this->assertEquals([new stdClass(), new stdClass()], $documentStore->getAllDocuments('users'));
    }

    public function test_dropping_non_existing_collection()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $documentStore->dropCollection('users');

        $this->assertEquals(0, $documentStore->countDocuments('users'));
    }

    public function test_replacing_document()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $documentStore->addDocument('users', '123', '{"name":"Johny"}');
        $documentStore->upsertDocument('users', '123', '{"name":"Johny Mac"}', expectedVersion: 1);

        $this->assertJsons('{"name":"Johny Mac"}', $documentStore->getDocument('users', '123'));
    }

    public function test_upserting_new_document()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->assertEquals(0, $documentStore->countDocuments('users'));

        $documentStore->upsertDocument('users', '123', '{"name":"Johny Mac"}', expectedVersion: 0);

        $this->assertJsons('{"name":"Johny Mac"}', $documentStore->getDocument('users', '123'));
    }

    public function test_excepting_if_trying_to_add_document_twice()
    {
        $ecotone = $this->bootstrapEcotone();
        $documentStore = $ecotone->getGateway(DocumentStore::class);

        $this->expectException(DocumentException::class);

        $documentStore->addDocument('users', '123', '{"name":"Johny"}');
        $documentStore->addDocument('users', '123', '{"name":"Johny Mac"}');
    }

    public function test_flow_test_uses_the_document_store_the_application_provides(): void
    {
        $providedDocumentStore = InMemoryDocumentStore::createEmpty();
        $ecotone = $this->bootstrapFlowTesting(
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), DocumentStore::class => $providedDocumentStore],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );

        $ecotone->getGateway(DocumentStore::class)->addDocument('users', '123', '{"name":"Johny"}');

        self::assertSame(1, $providedDocumentStore->countDocuments('users'));
        self::assertSame(0, $this->bootstrapEcotone()->getGateway(DocumentStore::class)->countDocuments('users'));
    }

    public function test_flow_test_uses_the_document_store_provided_under_the_configured_reference(): void
    {
        $providedDocumentStore = InMemoryDocumentStore::createEmpty();
        $ecotone = $this->bootstrapFlowTesting(
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory(), 'archive' => $providedDocumentStore],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDocumentStore(reference: 'archive')],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );

        $ecotone->getGateway('archive')->addDocument('users', '123', '{"name":"Johny"}');

        self::assertSame(1, $providedDocumentStore->countDocuments('users'));
    }

    public function test_aggregates_are_kept_in_the_document_store_the_application_provides(): void
    {
        $providedDocumentStore = InMemoryDocumentStore::createEmpty();

        $this->applicationKeepingAggregatesIn($providedDocumentStore)->sendCommandWithRouting('person.register', 'Johnny');

        self::assertSame('Johnny', $this->applicationKeepingAggregatesIn($providedDocumentStore)->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 'Johnny']));
        $this->expectException(AggregateNotFoundException::class);
        $this->applicationKeepingAggregatesIn(InMemoryDocumentStore::createEmpty())->sendQueryWithRouting('person.getName', metadata: ['aggregate.id' => 'Johnny']);
    }

    private function applicationKeepingAggregatesIn(DocumentStore $documentStore): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            [PersonKeptInProvidedDocumentStore::class],
            [DbalConnectionFactory::class => $this->getConnectionFactory(), DocumentStore::class => $documentStore],
            extensionObjects: [DbalConfiguration::createWithDefaults()->withDocumentStore(enableDocumentStoreStateStoredRepository: true)],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
        );
    }

    private function bootstrapEcotone(): FlowTestSupport
    {
        return $this->bootstrapFlowTesting(
            containerOrAvailableServices: [DbalConnectionFactory::class => $this->getConnectionFactory()],
            enabledModules: [ModulePackageList::DBAL_PACKAGE],
            pathToRootCatalog: __DIR__ . '/../../..',
            namespaces: [],
            environment: 'prod',
        );
    }

    private function cleanUpTables(): void
    {
        $connection = $this->getConnection();
        $schemaManager = $connection->createSchemaManager();

        foreach ($schemaManager->listTableNames() as $tableName) {
            if ($tableName === DbalDocumentStore::ECOTONE_DOCUMENT_STORE) {
                $schemaManager->dropTable($tableName);
            }
        }
    }

    private function assertJsons(string $expectedJson, string $givenJson): void
    {
        $this->assertEquals($expectedJson, json_encode(json_decode($givenJson, true)));
    }
}

#[Aggregate]
final class PersonKeptInProvidedDocumentStore
{
    #[Identifier]
    public string $name = '';

    #[CommandHandler('person.register')]
    public static function register(string $name): self
    {
        $person = new self();
        $person->name = $name;

        return $person;
    }

    #[QueryHandler('person.getName')]
    public function getName(): string
    {
        return $this->name;
    }
}
