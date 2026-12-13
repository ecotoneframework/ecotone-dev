<?php

namespace Ecotone\Dbal\DocumentStore;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\DocumentStore;
use Ecotone\Api\Messaging\InMemoryDocumentStore;
use Ecotone\Dbal\Configuration\StorageKeptInMemory;
use Ecotone\Dbal\Database\DbalTableManagerReference;
use Ecotone\Dbal\Database\DocumentStoreTableManager;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConsoleInvocationResolver;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\Gateway\GatewayProxyBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeaderBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayPayloadBuilder;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\HeaderBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\PayloadBuilder;
use Ecotone\Messaging\Store\Document\DocumentStoreMessageChannel;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class DbalDocumentStoreModule implements AnnotationModule
{
    public const ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME = 'ecotone_dbal_document_store_collection_name';
    public const ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID = 'ecotone_dbal_document_store_document_id';
    public const ECOTONE_DBAL_DOCUMENT_STORE_EXPECTED_VERSION = 'ecotone_dbal_document_store_expected_version';
    public const COLLECTION_NAME_PARAMETER = 'collectionName';
    public const DOCUMENT_ID_PARAMETER = 'documentId';
    public const DOCUMENT_PARAMETER = 'document';
    public const EXPECTED_VERSION_PARAMETER = 'expectedVersion';

    /**
     * @inheritDoc
     */
    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $extensionObjects, DbalConfiguration::createWithDefaults());
        $serviceConfiguration = ExtensionObjectResolver::resolveUnique(ServiceConfiguration::class, $extensionObjects, ServiceConfiguration::createWithDefaults());

        $isProvidedByApplication = ExtensionObjectResolver::contains(DocumentStoreProvidedByApplication::class, $extensionObjects);
        $isDocumentStoreActive = $dbalConfiguration->enableDbalDocumentStore && ! $isProvidedByApplication && ! StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore;
        $consoleInvocationPrefix = ConsoleInvocationResolver::resolveConsolePrefix(ExtensionObjectResolver::resolveUnique(BootstrapConfiguration::class, $extensionObjects, BootstrapConfiguration::createWithDefaults()));

        $messagingConfiguration->registerServiceDefinition(
            DocumentStoreTableManager::class,
            new Definition(DocumentStoreTableManager::class, [
                DbalDocumentStore::ECOTONE_DOCUMENT_STORE,
                $isDocumentStoreActive,
                $consoleInvocationPrefix,
                $dbalConfiguration->documentStoreConnectionReference,
            ])
        );

        if (! $dbalConfiguration->enableDbalDocumentStore || $isProvidedByApplication) {
            return;
        }

        $referenceName = $dbalConfiguration->dbalDocumentStoreReference;
        $inMemoryDocumentStore = InMemoryDocumentStore::createEmpty();

        $messagingConfiguration
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'dropCollection', DocumentStoreMessageChannel::dropCollection($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                        ]
                    )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'addDocument', DocumentStoreMessageChannel::addDocument($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                            GatewayHeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                            GatewayPayloadBuilder::create(self::DOCUMENT_PARAMETER),
                        ]
                    )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'updateDocument', DocumentStoreMessageChannel::updateDocument($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                            GatewayHeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                            GatewayPayloadBuilder::create(self::DOCUMENT_PARAMETER),
                            GatewayHeaderBuilder::create(self::EXPECTED_VERSION_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_EXPECTED_VERSION),
                        ]
                    )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'upsertDocument', DocumentStoreMessageChannel::upsertDocument($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                            GatewayHeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                            GatewayPayloadBuilder::create(self::DOCUMENT_PARAMETER),
                            GatewayHeaderBuilder::create(self::EXPECTED_VERSION_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_EXPECTED_VERSION),
                        ]
                    )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'deleteDocument', DocumentStoreMessageChannel::deleteDocument($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                            GatewayHeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                        ]
                    )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'getDocument', DocumentStoreMessageChannel::getDocument($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                            GatewayHeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                        ]
                    )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'findDocument', DocumentStoreMessageChannel::findDocument($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                            GatewayHeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                        ]
                    )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'getDocumentVersion', DocumentStoreMessageChannel::getDocumentVersion($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                            GatewayHeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                        ]
                    )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'countDocuments', DocumentStoreMessageChannel::countDocuments($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                        ]
                    )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($referenceName, DocumentStore::class, 'getAllDocuments', DocumentStoreMessageChannel::getAllDocuments($referenceName))
                    ->withParameterConverters(
                        [
                            GatewayHeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                        ]
                    )
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::dropCollection($referenceName), 'dropCollection', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                ])
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::addDocument($referenceName), 'addDocument', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                    HeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                    PayloadBuilder::create(self::DOCUMENT_PARAMETER),
                ])
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::updateDocument($referenceName), 'updateDocument', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                    HeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                    PayloadBuilder::create(self::DOCUMENT_PARAMETER),
                    HeaderBuilder::create(self::EXPECTED_VERSION_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_EXPECTED_VERSION),
                ])
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::upsertDocument($referenceName), 'upsertDocument', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                    HeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                    PayloadBuilder::create(self::DOCUMENT_PARAMETER),
                    HeaderBuilder::create(self::EXPECTED_VERSION_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_EXPECTED_VERSION),
                ])
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::deleteDocument($referenceName), 'deleteDocument', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                    HeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                ])
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::getDocument($referenceName), 'getDocument', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                    HeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                ])
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::findDocument($referenceName), 'findDocument', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                    HeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                ])
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::getDocumentVersion($referenceName), 'getDocumentVersion', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                    HeaderBuilder::create(self::DOCUMENT_ID_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_DOCUMENT_ID),
                ])
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::countDocuments($referenceName), 'countDocuments', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                ])
            )
            ->registerMessageHandler(
                new DbalDocumentStoreBuilder(DocumentStoreMessageChannel::getAllDocuments($referenceName), 'getAllDocuments', $dbalConfiguration->documentStoreConnectionReference, StorageKeptInMemory::resolvedFrom($extensionObjects)->documentStore, $inMemoryDocumentStore, [
                    HeaderBuilder::create(self::COLLECTION_NAME_PARAMETER, self::ECOTONE_DBAL_DOCUMENT_STORE_COLLECTION_NAME),
                ])
            );
    }

    /**
     * @inheritDoc
     */
    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self();
    }

    /**
     * @inheritDoc
     */
    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $serviceExtensions, DbalConfiguration::createWithDefaults());

        $extensions = [
            new DbalTableManagerReference(DocumentStoreTableManager::class, $dbalConfiguration->documentStoreConnectionReference),
        ];

        if ($dbalConfiguration->enableDocumentStoreStateStoredRepository) {
            $extensions[] = new DocumentStoreAggregateRepositoryBuilder(
                $dbalConfiguration->dbalDocumentStoreReference,
                $dbalConfiguration->documentStoreRelatedAggregates
            );
        }

        return [...$extensions, ...DbalDocumentStorePulseFeatures::reportedFor($serviceExtensions, $dbalConfiguration)];
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }
}
