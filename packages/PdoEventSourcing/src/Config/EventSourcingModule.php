<?php

namespace Ecotone\EventSourcing\Config;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\AggregateType;
use Ecotone\Api\Attribute\EventSourcingAggregate;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\PropagateHeaders;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\EventSourcing\EmitToStream;
use Ecotone\Api\EventSourcing\ErrorCode\DbalEventSourcingErrorCode;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\EventSourcing\EventStore;
use Ecotone\Api\EventSourcing\EventStreamEmitter;
use Ecotone\Api\EventSourcing\Stream;
use Ecotone\Api\EventSourcing\StreamConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\Api\Projecting\FromStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\StateStorage;
use Ecotone\Dbal\Configuration\FlowTestingDbalConnections;
use Ecotone\Dbal\Configuration\StorageKeptInMemory;
use Ecotone\Dbal\Database\DbalTableManagerReference;
use Ecotone\EventSourcing\AggregateStreamMapping;
use Ecotone\EventSourcing\AggregateTypeMapping;
use Ecotone\EventSourcing\Console\MigrateAggregateCounters;
use Ecotone\EventSourcing\Console\TagBackfillConsoleCommand;
use Ecotone\EventSourcing\Console\TagVerifySchemaConsoleCommand;
use Ecotone\EventSourcing\Database\EventStreamTableManager;
use Ecotone\EventSourcing\Database\MissingEventStreamTable;
use Ecotone\EventSourcing\Database\StreamTablePlacementCheck;
use Ecotone\EventSourcing\Database\TagTableManager;
use Ecotone\EventSourcing\Dbal\DbalEventStore;
use Ecotone\EventSourcing\Dbal\Tag\DbalAggregateCounterMigration;
use Ecotone\EventSourcing\Dbal\Tag\DbalTagCollaborator;
use Ecotone\EventSourcing\Dbal\Tag\DbalTagTables;
use Ecotone\EventSourcing\Dbal\Tag\EnterpriseDbalTagCollaborator;
use Ecotone\EventSourcing\Dbal\Tag\OpenCoreDbalTagCollaborator;
use Ecotone\EventSourcing\Dbal\Tag\TagSchemaVerifier;
use Ecotone\EventSourcing\Dbal\Tag\TagTransactionRequirement;
use Ecotone\EventSourcing\EventSerializer;
use Ecotone\EventSourcing\EventSourcingRepositoryBuilder;
use Ecotone\EventSourcing\EventStore\AppendStrategy\AppendStrategy;
use Ecotone\EventSourcing\EventStore\AsGivenRecordedEventFormat;
use Ecotone\EventSourcing\EventStore\DecisionLoad;
use Ecotone\EventSourcing\EventStore\GuardedTagBump;
use Ecotone\EventSourcing\EventStore\InMemoryEventStore;
use Ecotone\EventSourcing\EventStore\RecordedEventFormat;
use Ecotone\EventSourcing\EventStore\Tag\InMemoryTagCollaborator;
use Ecotone\EventSourcing\Mapping\EventMapper;
use Ecotone\EventSourcing\Projecting\PartitionState\ProjectionStateSharedByTenants;
use Ecotone\EventSourcing\Projecting\ProjectionInvariantGuard;
use Ecotone\EventSourcing\Projecting\StreamSource\TablesReadUnderSeveralReferenceNames;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\EventSourcing\Tagging\AggregateCounterTags;
use Ecotone\EventSourcing\Tagging\Config\DynamicConsistencyBoundary;
use Ecotone\EventSourcing\Tagging\CriteriaConnection;
use Ecotone\EventSourcing\Tagging\EventTagRegistryBuilder;
use Ecotone\EventSourcing\Tagging\TagConnections;
use Ecotone\EventSourcing\Tagging\TagResolver;
use Ecotone\Lite\Test\Configuration\EventStoreKeptInMemory;
use Ecotone\Lite\Test\Configuration\ProvidedReferences;
use Ecotone\Lite\Test\Configuration\ResolvesExtensionObjectsForFlowTesting;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ConsoleCommandModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\ConsoleInvocationResolver;
use Ecotone\Messaging\Config\Container\AttributeDefinition;
use Ecotone\Messaging\Config\Container\Compiler\ContainerImplementation;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\DefinitionHelper;
use Ecotone\Messaging\Config\Container\InterfaceToCallReference;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Handler\Filter\MessageFilterBuilder;
use Ecotone\Messaging\Handler\Gateway\GatewayProxyBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeaderBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayPayloadBuilder;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\HeaderBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\PayloadBuilder;
use Ecotone\Messaging\Handler\Router\RouterProcessorBuilder;
use Ecotone\Messaging\Handler\ServiceActivator\MessageProcessorActivatorBuilder;
use Ecotone\Messaging\Handler\Splitter\SplitterBuilder;
use Ecotone\Modelling\AggregateFlow\SaveAggregate\AggregateResolver\AggregateDefinitionRegistry;
use Ecotone\Modelling\Config\MessageBusChannel;
use Ecotone\Projecting\Config\StreamFilterRegistryModule;
use Ecotone\Projecting\ProjectingHeaders;
use Ecotone\Projecting\StreamFilter;
use Symfony\Component\Uid\Uuid;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class EventSourcingModule extends NoExternalConfigurationModule implements ResolvesExtensionObjectsForFlowTesting
{
    /**
     * @param array<string, Stream> $streamAttributes
     * @param array<string, string> $projectionStreamMapping
     * @param array<class-string, Stream> $streamsDeclaredOnProjections
     * @param array<class-string, EmitToStream> $emitToStreamOutsideProjections
     * @param array<string, string[]> $projectionSourceStreams
     * @param array<string, StreamFilter[]> $globalProjectionStreamFilters
     * @param array<string, StreamFilter[]> $partitionedProjectionStreamFilters
     * @param string[] $pollingProjectionNames
     * @param class-string[] $stateStoredCountedAggregateClasses
     * @param class-string[] $eventSourcedAggregateClasses
     * @param string[] $aggregateStreamNames
     */
    private function __construct(
        private AggregateStreamMapping $aggregateToStreamMapping,
        private AggregateTypeMapping $aggregateTypeMapping,
        private array $streamAttributes,
        private array $projectionStreamMapping,
        private array $streamsDeclaredOnProjections,
        private array $emitToStreamOutsideProjections,
        private array $projectionSourceStreams,
        private array $globalProjectionStreamFilters,
        private array $partitionedProjectionStreamFilters,
        private array $pollingProjectionNames,
        private bool $declaresStateStorage,
        private bool $declaresEventTagsOrCountedAggregates,
        private array $stateStoredCountedAggregateClasses,
        private array $eventSourcedAggregateClasses,
        private array $aggregateStreamNames,
    ) {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        $aggregateToStreamMapping = [];
        $streamAttributes = [];
        foreach ($annotationRegistrationService->findAnnotatedClasses(Stream::class) as $classWithCustomStream) {
            /** @var Stream $attribute */
            $attribute = $annotationRegistrationService->getAttributeForClass($classWithCustomStream, Stream::class);

            $aggregateToStreamMapping[$classWithCustomStream] = $attribute->name;
            $streamAttributes[$classWithCustomStream] = $attribute;
        }
        foreach ($annotationRegistrationService->findAnnotatedMethods(Stream::class) as $methodWithCustomStream) {
            $streamAttributes[$methodWithCustomStream->getClassName() . '::' . $methodWithCustomStream->getMethodName()] = $methodWithCustomStream->getAnnotationForMethod();
        }

        $aggregateTypeMapping = [];
        foreach ($annotationRegistrationService->findAnnotatedClasses(AggregateType::class) as $aggregateWithCustomType) {
            $attribute = $annotationRegistrationService->getAttributeForClass($aggregateWithCustomType, AggregateType::class);

            $aggregateTypeMapping[$aggregateWithCustomType] = $attribute->getName();
        }

        $projectionStreamMapping = [];
        $streamsDeclaredOnProjections = [];
        foreach ($annotationRegistrationService->findAnnotatedClasses(Projection::class) as $projectionClassName) {
            $projectionAttribute = $annotationRegistrationService->getAttributeForClass($projectionClassName, Projection::class);

            $projectionStreamMapping[$projectionAttribute->name] = StreamTableRegistry::DEFAULT_STREAM;
            if (isset($streamAttributes[$projectionClassName])) {
                $streamsDeclaredOnProjections[$projectionClassName] = $streamAttributes[$projectionClassName];
            }
        }
        $emitToStreamOutsideProjections = [];
        foreach ($annotationRegistrationService->findAnnotatedClasses(EmitToStream::class) as $emittingClassName) {
            $emitToStream = $annotationRegistrationService->getAttributeForClass($emittingClassName, EmitToStream::class);
            $projectionAttribute = $annotationRegistrationService->findAttributeForClass($emittingClassName, Projection::class);
            if ($projectionAttribute === null) {
                $emitToStreamOutsideProjections[$emittingClassName] = $emitToStream;
                continue;
            }
            $streamAttributes[$emittingClassName] = new Stream($emitToStream->stream);
            $projectionStreamMapping[$projectionAttribute->name] = $emitToStream->stream;
        }

        $projectionSourceStreams = [];
        $partitionedProjections = [];
        $pollingProjectionNames = [];
        foreach ($annotationRegistrationService->findAnnotatedClasses(Projection::class) as $projectionClassName) {
            $projectionAttribute = $annotationRegistrationService->getAttributeForClass($projectionClassName, Projection::class);
            if ($annotationRegistrationService->findAttributeForClass($projectionClassName, Partitioned::class) !== null) {
                $partitionedProjections[$projectionAttribute->name] = $projectionClassName;
            }
            if ($annotationRegistrationService->findAttributeForClass($projectionClassName, Polling::class) !== null) {
                $pollingProjectionNames[] = $projectionAttribute->name;
            }
            foreach ($annotationRegistrationService->getAnnotationsForClass($projectionClassName, FromStream::class) as $fromStream) {
                $projectionSourceStreams[$projectionAttribute->name][] = $fromStream->stream;
            }
        }

        $eventSourcedAggregateClasses = $annotationRegistrationService->findAnnotatedClasses(EventSourcingAggregate::class);
        $countedAggregateClasses = array_keys(AggregateCounterTags::declaredAggregateTypesOfCountedAggregatesIn($annotationRegistrationService));

        $projectionStreamFilters = StreamFilterRegistryModule::collectStreamFilters($annotationRegistrationService);

        return new self(
            aggregateToStreamMapping: AggregateStreamMapping::createWith($aggregateToStreamMapping),
            aggregateTypeMapping: AggregateTypeMapping::createWith($aggregateTypeMapping),
            streamAttributes: $streamAttributes,
            projectionStreamMapping: $projectionStreamMapping,
            streamsDeclaredOnProjections: $streamsDeclaredOnProjections,
            emitToStreamOutsideProjections: $emitToStreamOutsideProjections,
            projectionSourceStreams: $projectionSourceStreams,
            globalProjectionStreamFilters: array_diff_key($projectionStreamFilters, $partitionedProjections),
            partitionedProjectionStreamFilters: array_intersect_key($projectionStreamFilters, $partitionedProjections),
            pollingProjectionNames: $pollingProjectionNames,
            declaresStateStorage: $annotationRegistrationService->findAnnotatedClasses(StateStorage::class) !== [],
            declaresEventTagsOrCountedAggregates: EventTagRegistryBuilder::buildRawDefinitions($annotationRegistrationService) !== [] || $countedAggregateClasses !== [],
            stateStoredCountedAggregateClasses: array_values(array_diff($countedAggregateClasses, $eventSourcedAggregateClasses)),
            eventSourcedAggregateClasses: $eventSourcedAggregateClasses,
            aggregateStreamNames: array_values(array_unique(array_intersect_key($aggregateToStreamMapping, array_flip($eventSourcedAggregateClasses)))),
        );
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $eventSourcingConfiguration = ExtensionObjectResolver::resolveUnique(EventSourcingConfiguration::class, $extensionObjects, EventSourcingConfiguration::createWithDefaults());
        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $extensionObjects, DbalConfiguration::createWithDefaults());
        $serviceConfiguration = ExtensionObjectResolver::resolveUnique(ServiceConfiguration::class, $extensionObjects, ServiceConfiguration::createWithDefaults());
        $consoleInvocationPrefix = ConsoleInvocationResolver::resolveConsolePrefix(ExtensionObjectResolver::resolveUnique(BootstrapConfiguration::class, $extensionObjects, BootstrapConfiguration::createWithDefaults()));
        $dynamicConsistencyBoundary = DynamicConsistencyBoundary::resolveFrom($extensionObjects);

        EmitToStreamPlacementGuard::assertNoProjectionDeclaresAStream($this->streamsDeclaredOnProjections);
        EmitToStreamPlacementGuard::assertEmitToStreamIsDeclaredOnProjections($this->emitToStreamOutsideProjections);
        DatabaseEventStoreDbalModuleGuard::assertDbalModuleIsEnabled(EventStoreKeptInMemory::isDecidedBy($extensionObjects), ExtensionObjectResolver::resolveUnique(BootstrapConfiguration::class, $extensionObjects, BootstrapConfiguration::createWithDefaults()));

        $streamTableRegistry = $this->buildStreamTableRegistry($extensionObjects);
        if ($dynamicConsistencyBoundary->isEnabled()) {
            CrossConnectionAggregateBoundaryGuard::assertEveryStateStoredAggregateSavesOnTheEventStoreConnection(stateStoredAggregateClasses: $this->stateStoredCountedAggregateClasses, eventStoreKeptInMemory: EventStoreKeptInMemory::isDecidedBy($extensionObjects), eventStoreConnection: $streamTableRegistry->connectionReferenceFor(StreamTableRegistry::DEFAULT_STREAM), dbalConfiguration: $dbalConfiguration, storageKeptInMemory: StorageKeptInMemory::resolvedFrom($extensionObjects));
        }

        $messagingConfiguration->registerServiceDefinition(EventSourcingConfiguration::class, DefinitionHelper::buildDefinitionFromInstance($eventSourcingConfiguration));

        if (! EventStoreKeptInMemory::isDecidedBy($extensionObjects)) {
            $this->refuseProjectionsReadingUndeclaredStreams($streamTableRegistry, new MissingEventStreamTable($consoleInvocationPrefix));
            $messagingConfiguration->registerServiceDefinition(
                TablesReadUnderSeveralReferenceNames::class,
                TablesReadUnderSeveralReferenceNames::resolvedFrom($this->globalProjectionStreamFilters, $streamTableRegistry)->getDefinition(),
            );
            $this->refuseProjectionStateSharedByTenants(messagingConfiguration: $messagingConfiguration, extensionObjects: $extensionObjects, streamTableRegistry: $streamTableRegistry);
        }
        $messagingConfiguration->registerServiceDefinition(StreamTableRegistry::class, $streamTableRegistry->getDefinition());

        $this->registerStreamTables(
            messagingConfiguration: $messagingConfiguration,
            registry: $streamTableRegistry,
            streamsWithoutConnection: $this->streamsWithoutConnection($extensionObjects, $streamTableRegistry),
            consoleInvocationPrefix: $consoleInvocationPrefix,
            isStoredInDatabase: ! EventStoreKeptInMemory::isDecidedBy($extensionObjects),
            withTags: $this->declaresEventTagsOrCountedAggregates && $dynamicConsistencyBoundary->isEnabled(),
        );

        $moduleReferenceSearchService->store(AggregateStreamMapping::class, $this->aggregateToStreamMapping);
        $moduleReferenceSearchService->store(AggregateTypeMapping::class, $this->aggregateTypeMapping);

        $this->registerEventStoreInstance(messagingConfiguration: $messagingConfiguration, eventSourcingConfiguration: $eventSourcingConfiguration, streamTableRegistry: $streamTableRegistry, interfaceToCallRegistry: $interfaceToCallRegistry, dynamicConsistencyBoundary: $dynamicConsistencyBoundary, eventStoreKeptInMemory: EventStoreKeptInMemory::isDecidedBy($extensionObjects));
        $this->registerDbalTagCollaborator(messagingConfiguration: $messagingConfiguration, dynamicConsistencyBoundary: $dynamicConsistencyBoundary, dbalConfiguration: $dbalConfiguration, bootstrapConfiguration: ExtensionObjectResolver::resolveUnique(BootstrapConfiguration::class, $extensionObjects, BootstrapConfiguration::createWithDefaults()));
        $this->registerEventStore($messagingConfiguration);
        $this->registerEventStreamEmitter($messagingConfiguration);
    }

    /**
     * @param array<string, array{stream: string, configuration: string, configured: bool}> $streamsWithoutConnection
     */
    private function registerStreamTables(Configuration $messagingConfiguration, StreamTableRegistry $registry, array $streamsWithoutConnection, ?string $consoleInvocationPrefix, bool $isStoredInDatabase, bool $withTags): void
    {
        $messagingConfiguration->registerServiceDefinition(
            MissingEventStreamTable::class,
            new Definition(MissingEventStreamTable::class, [$consoleInvocationPrefix, $streamsWithoutConnection])
        );

        $aggregateTables = array_map($registry->tableFor(...), $this->aggregateStreamNames);
        foreach ($registry->connectionReferenceNames() as $connection) {
            $tables = $registry->tablesFor($connection);
            $checks = [];
            if ($registry->isDefaultConnection($connection)) {
                foreach ($streamsWithoutConnection as $table => $stream) {
                    $checks[] = StreamTablePlacementCheck::definitionFor(tableName: $table, connectionReferenceName: $connection, stream: $stream);
                }
            }

            $messagingConfiguration->registerServiceDefinition(
                self::tableManagerReferenceName(tableManager: EventStreamTableManager::class, connectionReferenceName: $connection, streamTableRegistry: $registry),
                new Definition(EventStreamTableManager::class, [$tables, $isStoredInDatabase, $consoleInvocationPrefix, $connection, array_values(array_intersect($aggregateTables, $tables)), $checks]),
            );
            $messagingConfiguration->registerServiceDefinition(
                self::tableManagerReferenceName(tableManager: TagTableManager::class, connectionReferenceName: $connection, streamTableRegistry: $registry),
                new Definition(TagTableManager::class, [$withTags && $isStoredInDatabase, $connection, $consoleInvocationPrefix])
            );
        }
    }

    private function refuseProjectionsReadingUndeclaredStreams(StreamTableRegistry $streamTableRegistry, MissingEventStreamTable $missingEventStreamTable): void
    {
        foreach ($this->projectionSourceStreams as $projectionName => $streamNames) {
            foreach ($streamNames as $streamName) {
                if (! $streamTableRegistry->isDeclared($streamName)) {
                    throw $missingEventStreamTable->undeclaredStreamReadByProjectionException($projectionName, $streamName, $streamTableRegistry->declaredStreamNames());
                }
            }
        }
    }

    /**
     * @param object[] $extensionObjects
     */
    private function refuseProjectionStateSharedByTenants(Configuration $messagingConfiguration, array $extensionObjects, StreamTableRegistry $streamTableRegistry): void
    {
        $projectionStateSharedByTenants = ProjectionStateSharedByTenants::resolvedFrom(
            globalProjectionStreamFilters: $this->globalProjectionStreamFilters,
            partitionedProjectionStreamFilters: $this->partitionedProjectionStreamFilters,
            pollingProjectionNames: $this->pollingProjectionNames,
            eventStreamingChannelAdapters: ExtensionObjectResolver::resolve(EventStreamingChannelAdapter::class, $extensionObjects),
            multiTenantConfigurations: ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects),
            streamTableRegistry: $streamTableRegistry,
        );
        if (! $this->declaresStateStorage) {
            $projectionStateSharedByTenants->refuseAny();
        }

        $messagingConfiguration->registerServiceDefinition(ProjectionStateSharedByTenants::class, $projectionStateSharedByTenants->getDefinition());
    }

    /**
     * @param object[] $extensionObjects
     */
    private function buildStreamTableRegistry(array $extensionObjects): StreamTableRegistry
    {
        $streamConfigurations = StreamConfigurationGuard::indexedByStreamName(ExtensionObjectResolver::resolve(StreamConfiguration::class, $extensionObjects));

        $defaultConnection = self::defaultStreamOnNamedConnectionIn($extensionObjects)->connection ?? DbalConnectionReference::DEFAULT;
        $streams = [
            StreamTableRegistry::DEFAULT_STREAM => [
                'table' => StreamTableRegistry::DEFAULT_STREAM,
                'connection' => $defaultConnection,
            ],
        ];

        foreach ($this->streamAttributes as $attribute) {
            $streams[$attribute->name] ??= ['table' => $attribute->name, 'connection' => $defaultConnection];
        }

        foreach ($streamConfigurations as $streamConfiguration) {
            $streams[$streamConfiguration->streamName] = [
                'table' => $streamConfiguration->tableName,
                'connection' => $streamConfiguration->connection ?? $defaultConnection,
            ];
        }

        StreamConfigurationGuard::assertOneStreamPerTable($streams, $streamConfigurations);

        return StreamTableRegistry::createWith($streams, $defaultConnection);
    }

    /**
     * @param object[] $extensionObjects
     * @return array<string, array{stream: string, configuration: string, configured: bool}>
     */
    private function streamsWithoutConnection(array $extensionObjects, StreamTableRegistry $streamTableRegistry): array
    {
        if ($streamTableRegistry->isDefaultConnection(DbalConnectionReference::DEFAULT)) {
            return [];
        }

        $configurations = StreamConfigurationGuard::indexedByStreamName(ExtensionObjectResolver::resolve(StreamConfiguration::class, $extensionObjects));
        $streams = [];
        foreach (array_diff($streamTableRegistry->declaredStreamNames(), [StreamTableRegistry::DEFAULT_STREAM]) as $streamName) {
            $configuration = $configurations[$streamName] ?? StreamConfiguration::create($streamName);
            if ($configuration->connection === null) {
                $streams[$configuration->tableName] = ['stream' => $streamName, 'configuration' => StreamConfigurationGuard::inPhp($configuration), 'configured' => isset($configurations[$streamName])];
            }
        }

        return $streams;
    }

    private function registerEventStoreInstance(
        Configuration $messagingConfiguration,
        EventSourcingConfiguration $eventSourcingConfiguration,
        StreamTableRegistry $streamTableRegistry,
        InterfaceToCallRegistry $interfaceToCallRegistry,
        DynamicConsistencyBoundary $dynamicConsistencyBoundary,
        bool $eventStoreKeptInMemory,
    ): void {
        $messagingConfiguration->registerServiceDefinition(
            EventSerializer::class,
            new Definition(EventSerializer::class, [
                new Reference(ConversionService::REFERENCE_NAME),
                new Reference(EventMapper::class),
            ])
        );

        $dynamicConsistencyBoundary->registerServicesForInMemoryStore($messagingConfiguration);

        if ($eventStoreKeptInMemory) {
            $messagingConfiguration->registerServiceDefinition(
                RecordedEventFormat::class,
                new Definition(AsGivenRecordedEventFormat::class, [new Reference(ConversionService::REFERENCE_NAME)])
            );
            $messagingConfiguration->registerServiceDefinition(
                InMemoryEventStore::class,
                new Definition(InMemoryEventStore::class, [Reference::to(AppendStrategy::class), Reference::to(InMemoryTagCollaborator::class), Reference::to(RecordedEventFormat::class), Reference::to(EcotoneClockInterface::class)])
            );
            $messagingConfiguration->registerServiceDefinition(
                EventStoreReference::EVENT_STORE_INSTANCE,
                new Reference(InMemoryEventStore::class)
            );
            $messagingConfiguration->registerServiceDefinition(
                GuardedTagBump::class,
                new Reference(InMemoryEventStore::class),
            );
            $messagingConfiguration->registerServiceDefinition(
                DecisionLoad::class,
                new Reference(InMemoryEventStore::class),
            );

            return;
        }

        $connectionFactories = [];
        foreach ($streamTableRegistry->connectionReferenceNames() as $connectionReferenceName) {
            $connectionFactories[$connectionReferenceName] = new Reference($connectionReferenceName, ContainerImplementation::NULL_ON_INVALID_REFERENCE);
        }

        $messagingConfiguration->registerServiceDefinition(
            DbalEventStore::class,
            new Definition(DbalEventStore::class, [
                new Reference(StreamTableRegistry::class),
                $connectionFactories,
                new Reference(EventSerializer::class),
                $eventSourcingConfiguration->getLoadBatchSize(),
                new Reference(DbalTagCollaborator::class),
                new Reference(ProjectionInvariantGuard::class),
                new Reference(AppendStrategy::class),
                new Reference(MissingEventStreamTable::class),
                new Reference(EcotoneClockInterface::class),
            ])
        );
        $messagingConfiguration->registerServiceDefinition(
            EventStoreReference::EVENT_STORE_INSTANCE,
            new Reference(DbalEventStore::class)
        );
        $messagingConfiguration->registerServiceDefinition(
            GuardedTagBump::class,
            new Reference(DbalEventStore::class)
        );
        $messagingConfiguration->registerServiceDefinition(
            DecisionLoad::class,
            new Reference(DbalEventStore::class)
        );

        if ($dynamicConsistencyBoundary->isEnabled()) {
            $messagingConfiguration->registerServiceDefinition(
                MigrateAggregateCounters::class,
                new Definition(MigrateAggregateCounters::class, [
                    new Reference($streamTableRegistry->connectionReferenceFor(StreamTableRegistry::DEFAULT_STREAM)),
                    new Reference(AggregateCounterTags::class),
                    new Reference(AggregateDefinitionRegistry::class),
                    new Definition(DbalAggregateCounterMigration::class, [
                        new Definition(DbalTagTables::class, [new Reference(TagTableManager::class), new Reference(StreamTableRegistry::class)]),
                    ]),
                ])
            );
            $this->registerConsoleCommand(
                methodName: 'migrate',
                commandName: 'ecotone:event-store:migrate-aggregate-counters',
                className: MigrateAggregateCounters::class,
                configuration: $messagingConfiguration,
                interfaceToCallRegistry: $interfaceToCallRegistry,
                description: 'After stopping all writers, move the counters of a composite aggregate type to alphabetical identifier order'
            );
        }

        $messagingConfiguration->registerServiceDefinition(
            TagBackfillConsoleCommand::class,
            new Definition(TagBackfillConsoleCommand::class, [new Reference(DbalEventStore::class)])
        );
        $messagingConfiguration->registerServiceDefinition(
            TagSchemaVerifier::class,
            new Definition(TagSchemaVerifier::class, [])
        );
        $messagingConfiguration->registerServiceDefinition(
            TagVerifySchemaConsoleCommand::class,
            new Definition(TagVerifySchemaConsoleCommand::class, [
                new Reference(DbalEventStore::class),
                new Reference(StreamTableRegistry::class),
                new Reference(TagSchemaVerifier::class),
                $dynamicConsistencyBoundary->isEnabled(),
            ])
        );

        $this->registerConsoleCommand(
            'backfill',
            'ecotone:event-store:backfill-tags',
            TagBackfillConsoleCommand::class,
            $messagingConfiguration,
            $interfaceToCallRegistry,
            'Indexes #[EventTag] rows for events recorded before their class declared its current tags'
        );
        $this->registerConsoleCommand(
            'verify',
            'ecotone:event-store:verify-schema',
            TagVerifySchemaConsoleCommand::class,
            $messagingConfiguration,
            $interfaceToCallRegistry,
            'Checks the tag tables\' primary keys/collation and given legacy streams\' aggregate NOT NULL constraints'
        );
    }

    private function registerDbalTagCollaborator(Configuration $messagingConfiguration, DynamicConsistencyBoundary $dynamicConsistencyBoundary, DbalConfiguration $dbalConfiguration, BootstrapConfiguration $bootstrapConfiguration): void
    {
        $messagingConfiguration->registerServiceDefinition(
            TagTransactionRequirement::class,
            new Definition(TagTransactionRequirement::class, [Reference::to(StreamTableRegistry::class), $dbalConfiguration->defaultConnectionReferenceNames ?: [DbalConnectionReference::DEFAULT]]),
        );
        $messagingConfiguration->registerServiceDefinition(
            OpenCoreDbalTagCollaborator::class,
            new Definition(OpenCoreDbalTagCollaborator::class),
        );
        $messagingConfiguration->registerServiceDefinition(
            EnterpriseDbalTagCollaborator::class,
            new Definition(EnterpriseDbalTagCollaborator::class, [Reference::to(TagResolver::class), Reference::to(LoggingGateway::class), Reference::to(TagTableManager::class), Reference::to(StreamTableRegistry::class), Reference::to(CriteriaConnection::class), Reference::to(TagTransactionRequirement::class), ! $bootstrapConfiguration->isModulePackageEnabled(ModulePackageList::TEST_PACKAGE)]),
        );
        $messagingConfiguration->registerServiceDefinition(
            DbalTagCollaborator::class,
            $dynamicConsistencyBoundary->definitionFor(DbalTagCollaborator::class, OpenCoreDbalTagCollaborator::class, EnterpriseDbalTagCollaborator::class),
        );
    }

    private function registerConsoleCommand(
        string $methodName,
        string $commandName,
        string $className,
        Configuration $configuration,
        InterfaceToCallRegistry $interfaceToCallRegistry,
        string $description = ''
    ): void {
        [$messageHandlerBuilder, $oneTimeCommandConfiguration] = ConsoleCommandModule::prepareConsoleCommandForReference(
            new Reference($className),
            new InterfaceToCallReference($className, $methodName),
            $commandName,
            $interfaceToCallRegistry,
            $description
        );

        $configuration
            ->registerMessageHandler($messageHandlerBuilder)
            ->registerConsoleCommand($oneTimeCommandConfiguration);
    }

    private static function tableManagerReferenceName(string $tableManager, string $connectionReferenceName, StreamTableRegistry $streamTableRegistry): string
    {
        return $streamTableRegistry->isDefaultConnection($connectionReferenceName) ? $tableManager : $tableManager . '.' . $connectionReferenceName;
    }

    public function resolveForFlowTesting(array $extensionObjects, ProvidedReferences $providedReferences): array
    {
        $connections = new FlowTestingDbalConnections($providedReferences, $extensionObjects);
        $isConfigured = ExtensionObjectResolver::contains(EventSourcingConfiguration::class, $extensionObjects);
        $defaultStream = self::defaultStreamOnNamedConnectionIn($extensionObjects);
        $connection = $defaultStream->connection ?? DbalConnectionReference::DEFAULT;

        if ($connections->has($connection)) {
            return $isConfigured ? $extensionObjects : [...$extensionObjects, EventSourcingConfiguration::createWithDefaults()];
        }
        if (! $isConfigured && $defaultStream === null) {
            return [...$extensionObjects, EventSourcingConfiguration::createWithDefaults(), new EventStoreKeptInMemory()];
        }

        $configuredThrough = $defaultStream === null ? 'EventSourcingConfiguration' : StreamConfigurationGuard::inPhp($defaultStream);
        throw ConfigurationException::create(
            "The event store is configured on connection `{$connection}` through {$configuredThrough}, but this flow test was given no such connection, so the events would have nowhere to be stored. "
            . "Either pass the connection: EcotoneLite::bootstrapFlowTesting(containerOrAvailableServices: ['{$connection}' => new DbalConnectionFactory(\$dsn)]), "
            . "or leave {$configuredThrough} out of this flow test, which then keeps its events in memory.",
            DbalEventSourcingErrorCode::FlowTestWithoutEventStoreConnection
        );
    }

    /**
     * @param object[] $extensionObjects
     */
    private static function defaultStreamOnNamedConnectionIn(array $extensionObjects): ?StreamConfiguration
    {
        foreach (ExtensionObjectResolver::resolve(StreamConfiguration::class, $extensionObjects) as $streamConfiguration) {
            if ($streamConfiguration->isForDefault && $streamConfiguration->connection !== null) {
                return $streamConfiguration;
            }
        }

        return null;
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        $eventSourcingConfiguration = ExtensionObjectResolver::resolveUnique(EventSourcingConfiguration::class, $serviceExtensions, EventSourcingConfiguration::createWithDefaults());
        $streamTableRegistry = $this->buildStreamTableRegistry($serviceExtensions);

        $tableManagerReferences = [];
        foreach ($streamTableRegistry->connectionReferenceNames() as $connectionReferenceName) {
            foreach ([EventStreamTableManager::class, TagTableManager::class] as $tableManager) {
                $tableManagerReferences[] = new DbalTableManagerReference(self::tableManagerReferenceName(tableManager: $tableManager, connectionReferenceName: $connectionReferenceName, streamTableRegistry: $streamTableRegistry), $connectionReferenceName);
            }
        }

        return [
            ...$this->buildEventSourcingRepositoryBuilder($serviceExtensions),
            ...$tableManagerReferences,
            $this->tagConnections($streamTableRegistry),
            ...(EventStoreKeptInMemory::isDecidedBy($serviceExtensions) ? [] : StreamConnectionNotices::of(streamsWithoutConnection: $this->streamsWithoutConnection($serviceExtensions, $streamTableRegistry), projectionStreamFilters: $this->partitionedProjectionStreamFilters, streamTableRegistry: $streamTableRegistry)),
            ...EventStorePulseFeatures::reportedFor(serviceExtensions: $serviceExtensions, configuration: $eventSourcingConfiguration, streamTableRegistry: $streamTableRegistry),
        ];
    }

    private function tagConnections(StreamTableRegistry $streamTableRegistry): TagConnections
    {
        $connectionsByStreamName = [];
        foreach ($streamTableRegistry->declaredStreamNames() as $streamName) {
            $connectionsByStreamName[$streamName] = $streamTableRegistry->connectionReferenceFor($streamName);
        }

        return TagConnections::createWith(
            eventStoreConnection: $streamTableRegistry->connectionReferenceFor(StreamTableRegistry::DEFAULT_STREAM),
            connectionsByStreamName: $connectionsByStreamName,
            streamNamesByEventSourcedAggregate: [
                ...array_fill_keys($this->eventSourcedAggregateClasses, null),
                ...array_intersect_key($this->aggregateToStreamMapping->getAggregateToStreamMapping(), array_flip($this->eventSourcedAggregateClasses)),
            ],
        );
    }

    private function buildEventSourcingRepositoryBuilder(array $serviceExtensions): array
    {
        foreach ($serviceExtensions as $serviceExtension) {
            if ($serviceExtension instanceof EventSourcingRepositoryBuilder) {
                return [];
            }
        }

        $eventSourcingRepositories = [];
        foreach ($serviceExtensions as $extensionObject) {
            if ($extensionObject instanceof EventSourcingConfiguration) {
                $eventSourcingRepositories[] = EventSourcingRepositoryBuilder::create();
            }
        }

        return $eventSourcingRepositories ?: [EventSourcingRepositoryBuilder::create()];
    }

    private function registerEventStore(Configuration $configuration): void
    {
        $this->registerEventStoreAction(
            'appendTo',
            [HeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName'), PayloadBuilder::create('streamEvents'), HeaderBuilder::createOptional('appendCondition', 'ecotone.eventSourcing.eventStore.appendCondition')],
            [GatewayHeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName'), GatewayPayloadBuilder::create('streamEvents'), GatewayHeaderBuilder::create('appendCondition', 'ecotone.eventSourcing.eventStore.appendCondition')],
            $configuration
        );

        $this->registerEventStoreAction(
            'delete',
            [HeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName')],
            [GatewayHeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName')],
            $configuration
        );

        $this->registerEventStoreAction(
            'hasStream',
            [HeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName')],
            [GatewayHeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName')],
            $configuration
        );

        $this->registerEventStoreAction(
            'load',
            [HeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName'), HeaderBuilder::create('fromNumber', 'ecotone.eventSourcing.eventStore.fromNumber'), HeaderBuilder::createOptional('count', 'ecotone.eventSourcing.eventStore.count'), HeaderBuilder::createOptional('metadataMatcher', 'ecotone.eventSourcing.eventStore.metadataMatcher'), HeaderBuilder::create('deserialize', 'ecotone.eventSourcing.eventStore.deserialize')],
            [GatewayHeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName'), GatewayHeaderBuilder::create('fromNumber', 'ecotone.eventSourcing.eventStore.fromNumber'), GatewayHeaderBuilder::create('count', 'ecotone.eventSourcing.eventStore.count'), GatewayHeaderBuilder::create('metadataMatcher', 'ecotone.eventSourcing.eventStore.metadataMatcher'), GatewayHeaderBuilder::create('deserialize', 'ecotone.eventSourcing.eventStore.deserialize')],
            $configuration
        );

        $this->registerEventStoreAction(
            'loadAggregateEvents',
            [
                HeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName'),
                HeaderBuilder::createOptional('aggregateType', 'ecotone.eventSourcing.eventStore.aggregateType'),
                HeaderBuilder::create('aggregateId', 'ecotone.eventSourcing.eventStore.aggregateId'),
                HeaderBuilder::create('fromVersion', 'ecotone.eventSourcing.eventStore.fromVersion'),
                HeaderBuilder::createOptional('count', 'ecotone.eventSourcing.eventStore.count'),
                HeaderBuilder::create('eventNames', 'ecotone.eventSourcing.eventStore.eventNames'),
                HeaderBuilder::create('deserialize', 'ecotone.eventSourcing.eventStore.deserialize'),
            ],
            [
                GatewayHeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName'),
                GatewayHeaderBuilder::create('aggregateType', 'ecotone.eventSourcing.eventStore.aggregateType'),
                GatewayHeaderBuilder::create('aggregateId', 'ecotone.eventSourcing.eventStore.aggregateId'),
                GatewayHeaderBuilder::create('fromVersion', 'ecotone.eventSourcing.eventStore.fromVersion'),
                GatewayHeaderBuilder::create('count', 'ecotone.eventSourcing.eventStore.count'),
                GatewayHeaderBuilder::create('eventNames', 'ecotone.eventSourcing.eventStore.eventNames'),
                GatewayHeaderBuilder::create('deserialize', 'ecotone.eventSourcing.eventStore.deserialize'),
            ],
            $configuration
        );

        $this->registerEventStoreAction(
            'loadByCriteria',
            [PayloadBuilder::create('criteria')],
            [GatewayPayloadBuilder::create('criteria')],
            $configuration
        );
    }

    private function registerEventStoreAction(string $methodName, array $endpointConverters, array $gatewayConverters, Configuration $configuration): void
    {
        $messageHandlerBuilder = EventStoreBuilder::create(methodName: $methodName, parameterConverters: $endpointConverters, eventStoreReference: new Reference(EventStoreReference::EVENT_STORE_INSTANCE));
        $configuration->registerMessageHandler($messageHandlerBuilder);

        $configuration->registerGatewayBuilder(
            GatewayProxyBuilder::create(
                referenceName: EventStore::class,
                interfaceName: EventStore::class,
                methodName: $methodName,
                requestChannelName: $messageHandlerBuilder->getInputMessageChannelName(),
            )
                ->withParameterConverters($gatewayConverters)
        );
    }

    private function registerEventStreamEmitter(Configuration $configuration): void
    {
        $eventStoreHandler = EventStoreBuilder::create('appendTo', [HeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName'), PayloadBuilder::create('streamEvents'), HeaderBuilder::createOptional('appendCondition', 'ecotone.eventSourcing.eventStore.appendCondition')], new Reference(EventStoreReference::EVENT_STORE_INSTANCE))
            ->withInputChannelName(Uuid::v7()->toRfc4122())
        ;
        $configuration->registerMessageHandler($eventStoreHandler);

        $eventBusChannelName = Uuid::v7()->toRfc4122();
        $configuration->registerMessageHandler(
            SplitterBuilder::createMessagePayloadSplitter()
                ->withInputChannelName($eventBusChannelName)
                ->withOutputMessageChannel(MessageBusChannel::EVENT_CHANNEL_NAME_BY_OBJECT)
        );

        $linkingRouterHandler =
            MessageProcessorActivatorBuilder::create()
                ->withInputChannelName(Uuid::v7()->toRfc4122())
                ->chain(new Definition(DeclaredStreamValidator::class, [new Reference(StreamTableRegistry::class)]))
                ->chain(MessageFilterBuilder::createNotBoolHeaderFilter(ProjectingHeaders::PROJECTION_LIVE, false))
                ->chain(RouterProcessorBuilder::createRecipientListRouter([
                    $eventStoreHandler->getInputMessageChannelName(),
                    $eventBusChannelName,
                ]));
        $configuration->registerMessageHandler($linkingRouterHandler);

        $configuration->registerGatewayBuilder(
            GatewayProxyBuilder::create(EventStreamEmitter::class, EventStreamEmitter::class, 'linkTo', $linkingRouterHandler->getInputMessageChannelName())
                ->withEndpointAnnotations([new AttributeDefinition(PropagateHeaders::class)])
                ->withParameterConverters([GatewayHeaderBuilder::create('streamName', 'ecotone.eventSourcing.eventStore.streamName'), GatewayPayloadBuilder::create('streamEvents')], )
        );

        $emittingRouterHandler =
            MessageProcessorActivatorBuilder::create()
                ->withInputChannelName(Uuid::v7()->toRfc4122())
                ->chain(new Definition(RunningProjectionValidator::class))
                ->chain(new Definition(StreamNameMapper::class, [Reference::to(MessageBuilder::class), $this->projectionStreamMapping]))
                ->chain(MessageFilterBuilder::createNotBoolHeaderFilter(ProjectingHeaders::PROJECTION_LIVE))
                ->chain(RouterProcessorBuilder::createRecipientListRouter([
                    $eventStoreHandler->getInputMessageChannelName(),
                    $eventBusChannelName,
                ]));
        $configuration->registerMessageHandler($emittingRouterHandler);

        $configuration->registerGatewayBuilder(
            GatewayProxyBuilder::create(EventStreamEmitter::class, EventStreamEmitter::class, 'emit', $emittingRouterHandler->getInputMessageChannelName())
                ->withEndpointAnnotations([new AttributeDefinition(PropagateHeaders::class)])
                ->withParameterConverters([GatewayPayloadBuilder::create('streamEvents')])
        );
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::EVENT_SOURCING_PACKAGE;
    }
}
