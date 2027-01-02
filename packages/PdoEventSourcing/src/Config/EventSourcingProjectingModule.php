<?php

/*
 * licence Apache-2.0
 */
declare(strict_types=1);

namespace Ecotone\EventSourcing\Config;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Api\EventSourcing\ErrorCode\DbalProjectingErrorCode;
use Ecotone\Api\EventSourcing\EventSourcingConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Projecting\EventStreamingChannelAdapter;
use Ecotone\Api\Projecting\FromAggregateStream;
use Ecotone\Api\Projecting\Partitioned;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionStateGateway;
use Ecotone\Dbal\Connection\ConnectionUsedByEcotone;
use Ecotone\Dbal\Database\DbalTableManagerReference;
use Ecotone\EventSourcing\Database\ProjectionStateTableManager;
use Ecotone\EventSourcing\Dbal\DbalEventStore;
use Ecotone\EventSourcing\Dbal\Tag\DbalTagIndex;
use Ecotone\EventSourcing\EventSerializer;
use Ecotone\EventSourcing\EventStore\InMemoryEventStore;
use Ecotone\EventSourcing\Mapping\EventMapper;
use Ecotone\EventSourcing\Projecting\AggregateIdPartitionProvider;
use Ecotone\EventSourcing\Projecting\DbalTagPartitionProvider;
use Ecotone\EventSourcing\Projecting\PartitionState\DbalProjectionStateStorage;
use Ecotone\EventSourcing\Projecting\PartitionState\ProjectionStateSharedByTenants;
use Ecotone\EventSourcing\Projecting\ProjectionInvariantGuard;
use Ecotone\EventSourcing\Projecting\StreamSource\EventStoreAggregateStreamSource;
use Ecotone\EventSourcing\Projecting\StreamSource\EventStoreGlobalStreamSource;
use Ecotone\EventSourcing\Projecting\StreamSource\TablesReadUnderSeveralReferenceNames;
use Ecotone\EventSourcing\Projecting\TagPartitionSource;
use Ecotone\EventSourcing\StreamTableRegistry;
use Ecotone\EventSourcing\Tagging\TagConnections;
use Ecotone\Lite\Test\Configuration\EventStoreKeptInMemory;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\ConsoleInvocationResolver;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\InterfaceToCallReference;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\Gateway\GatewayProxyBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeaderBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeaderValueBuilder;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\HeaderBuilder;
use Ecotone\Messaging\Handler\ServiceActivator\MessageProcessorActivatorBuilder;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Projecting\Config\StreamFilterRegistryModule;
use Ecotone\Projecting\InMemory\InMemoryEventStoreStreamSource;
use Ecotone\Projecting\InMemory\InMemoryProjectionStateStorage;
use Ecotone\Projecting\InMemory\InMemoryTagPartitionProvider;
use Ecotone\Projecting\PartitionProviderReference;
use Ecotone\Projecting\ProjectionRegistry;
use Ecotone\Projecting\ProjectionStateHandler;
use Ecotone\Projecting\ProjectionStateStorageReference;
use Ecotone\Projecting\StreamFilter;
use Ecotone\Projecting\StreamFilterRegistry;
use Ecotone\Projecting\StreamSourceReference;

use function in_array;

#[ModuleAnnotation]
final class EventSourcingProjectingModule implements AnnotationModule
{
    /**
     * @param string[] $projectionNames
     * @param string[] $partitionedProjectionNames
     * @param string[] $globalStreamProjectionNames
     * @param array<array{className: string, methodName: string, projectionName: string, aggregateIdParam: ?string, streamName: ?string, aggregateType: ?string, partitionedByTag: bool}> $v2StateGateways
     * @param array<string, array<string, string>> $projectionInvariantGuardMap stream name => (event name or '*' => projection name)
     * @param string[] $tagPartitionedProjectionNames
     */
    public function __construct(
        private array $projectionNames,
        private array $partitionedProjectionNames,
        private array $globalStreamProjectionNames,
        private array $v2StateGateways = [],
        private array $projectionInvariantGuardMap = [],
        private array $tagPartitionedProjectionNames = [],
    ) {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        $allStreamFilters = StreamFilterRegistryModule::collectStreamFilters($annotationRegistrationService, $interfaceToCallRegistry);

        [$partitionedProjectionNames, $globalStreamProjectionNames] = self::resolveProjectionTypes($annotationRegistrationService, $allStreamFilters);
        $projectionInvariantGuardMap = self::resolveProjectionInvariantGuardMap($allStreamFilters);

        $projectionNames = [];
        foreach ($annotationRegistrationService->findAnnotatedClasses(Projection::class) as $projectionClassName) {
            $projectionAttribute = $annotationRegistrationService->getAttributeForClass($projectionClassName, Projection::class);
            $projectionNames[] = $projectionAttribute->name;
        }

        $tagPartitionedProjectionNames = StreamFilterRegistryModule::tagPartitionedProjectionNames($annotationRegistrationService);
        $v2StateGateways = [];
        foreach ($annotationRegistrationService->findAnnotatedMethods(ProjectionStateGateway::class) as $gatewayAnnotation) {
            /** @var ProjectionStateGateway $attribute */
            $attribute = $gatewayAnnotation->getAnnotationForMethod();
            if (! in_array($attribute->getProjectionName(), $projectionNames, true)) {
                continue;
            }

            $interfaceToCall = $interfaceToCallRegistry->getFor(
                $gatewayAnnotation->getClassName(),
                $gatewayAnnotation->getMethodName()
            );
            $aggregateIdParam = null;
            foreach ($interfaceToCall->getInterfaceParameters() as $parameter) {
                $aggregateIdParam = $parameter->getName();
                break;
            }

            $streamName = null;
            $aggregateType = null;
            $partitionedByTag = in_array($attribute->getProjectionName(), $tagPartitionedProjectionNames, true);
            if ($aggregateIdParam !== null && ! $partitionedByTag) {
                $streamFilter = self::resolveStreamFilterForGateway(
                    $annotationRegistrationService,
                    $gatewayAnnotation->getClassName(),
                    $gatewayAnnotation->getMethodName(),
                    $attribute->getProjectionName(),
                    $allStreamFilters,
                );
                $streamName = $streamFilter->streamName;
                $aggregateType = $streamFilter->aggregateType;
            }

            $v2StateGateways[] = [
                'className' => $gatewayAnnotation->getClassName(),
                'methodName' => $gatewayAnnotation->getMethodName(),
                'projectionName' => $attribute->getProjectionName(),
                'aggregateIdParam' => $aggregateIdParam,
                'streamName' => $streamName,
                'aggregateType' => $aggregateType,
                'partitionedByTag' => $partitionedByTag,
            ];
        }

        return new self(
            $projectionNames,
            $partitionedProjectionNames,
            $globalStreamProjectionNames,
            $v2StateGateways,
            $projectionInvariantGuardMap,
            $tagPartitionedProjectionNames,
        );
    }

    /**
     * @param array<string, StreamFilter[]> $allStreamFilters
     * @return array<string, array<string, string>> stream name => (event name or '*' => projection name)
     */
    private static function resolveProjectionInvariantGuardMap(array $allStreamFilters): array
    {
        $guardMap = [];
        foreach ($allStreamFilters as $projectionName => $streamFilters) {
            foreach ($streamFilters as $streamFilter) {
                if ($streamFilter->aggregateType === null) {
                    continue;
                }

                $eventNames = $streamFilter->eventNames === [] ? ['*'] : $streamFilter->eventNames;
                foreach ($eventNames as $eventName) {
                    $guardMap[$streamFilter->streamName][$eventName] ??= $projectionName;
                }
            }
        }

        return $guardMap;
    }

    /**
     * @param array<string, StreamFilter[]> $allStreamFilters
     */
    private static function resolveStreamFilterForGateway(
        AnnotationFinder $annotationFinder,
        string $gatewayClassName,
        string $gatewayMethodName,
        string $projectionName,
        array $allStreamFilters,
    ): StreamFilter {
        $methodAnnotations = $annotationFinder->getAnnotationsForMethod($gatewayClassName, $gatewayMethodName);
        foreach ($methodAnnotations as $annotation) {
            if ($annotation instanceof FromAggregateStream) {
                return StreamFilterRegistryModule::resolveFromAggregateStream($annotationFinder, $annotation, $projectionName);
            }
        }

        $streamFilters = $allStreamFilters[$projectionName] ?? [];
        $partitionedFilters = array_filter($streamFilters, fn (StreamFilter $f) => $f->aggregateType !== null);

        if (count($partitionedFilters) === 0) {
            throw ConfigurationException::create(
                "#[ProjectionStateGateway('{$projectionName}')] on {$gatewayClassName}::{$gatewayMethodName}() has a parameter for aggregate identifier, "
                . "but projection '{$projectionName}' has no streams with aggregate type. Use #[FromStream] with aggregateType or #[FromAggregateStream] on the projection.",
                DbalProjectingErrorCode::StateGatewayWithoutAggregateStream
            );
        }

        if (count($partitionedFilters) > 1) {
            throw ConfigurationException::create(
                "#[ProjectionStateGateway('{$projectionName}')] on {$gatewayClassName}::{$gatewayMethodName}() cannot resolve which stream to use for partition key "
                . "because projection '{$projectionName}' has multiple streams. Add #[FromAggregateStream(AggregateClass::class)] on the gateway method to disambiguate.",
                DbalProjectingErrorCode::StateGatewayWithAmbiguousStream
            );
        }

        return reset($partitionedFilters);
    }

    /**
     * @param array<string, StreamFilter[]> $allStreamFilters
     * @return array{list<string>, list<string>}
     */
    private static function resolveProjectionTypes(
        AnnotationFinder $annotationRegistrationService,
        array $allStreamFilters,
    ): array {
        $partitionedProjectionNames = [];
        $globalStreamProjectionNames = [];

        foreach ($allStreamFilters as $projectionName => $streamFilters) {
            $projectionClass = null;
            foreach ($annotationRegistrationService->findAnnotatedClasses(Projection::class) as $classname) {
                $projectionAttribute = $annotationRegistrationService->getAttributeForClass($classname, Projection::class);
                if ($projectionAttribute->name === $projectionName) {
                    $projectionClass = $classname;
                    break;
                }
            }

            if ($projectionClass === null) {
                continue;
            }

            $partitionedAttribute = $annotationRegistrationService->findAttributeForClass($projectionClass, Partitioned::class);
            $isPartitioned = $partitionedAttribute !== null;

            foreach ($streamFilters as $streamFilter) {
                if ($streamFilter->tag !== null) {
                    continue;
                }
                if ($isPartitioned && ! $streamFilter->aggregateType) {
                    throw ConfigurationException::create("Aggregate type must be provided for projection {$projectionName} as partition header name is provided", DbalProjectingErrorCode::PartitionHeaderWithoutAggregateType);
                }
                if ($isPartitioned) {
                    if (! in_array($projectionName, $partitionedProjectionNames, true)) {
                        $partitionedProjectionNames[] = $projectionName;
                    }
                } else {
                    if (! in_array($projectionName, $globalStreamProjectionNames, true)) {
                        $globalStreamProjectionNames[] = $projectionName;
                    }
                }
            }
        }

        return [$partitionedProjectionNames, $globalStreamProjectionNames];
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $eventSourcingConfiguration = ExtensionObjectResolver::resolveUnique(EventSourcingConfiguration::class, $extensionObjects, EventSourcingConfiguration::createWithDefaults());
        $serviceConfiguration = ExtensionObjectResolver::resolveUnique(ServiceConfiguration::class, $extensionObjects, ServiceConfiguration::createWithDefaults());
        $consoleInvocationPrefix = ConsoleInvocationResolver::resolveConsolePrefix(ExtensionObjectResolver::resolveUnique(BootstrapConfiguration::class, $extensionObjects, BootstrapConfiguration::createWithDefaults()));
        $multiTenantConfigurations = ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects);

        if (! empty($multiTenantConfigurations) && ! empty($this->projectionNames) && ! $messagingConfiguration->isRunningForEnterpriseLicence()) {
            throw LicensingException::create('Using Multi-Tenant connection with Projection requires Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise for details.', LicenceErrorCode::MultiTenantProjection);
        }

        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof EventStreamingChannelAdapter) {
                $this->globalStreamProjectionNames[] = $extensionObject->getProjectionName();
            }
        }

        $messagingConfiguration->registerServiceDefinition(
            ProjectionInvariantGuard::class,
            new Definition(ProjectionInvariantGuard::class, [$this->projectionInvariantGuardMap])
        );

        $hasProjections = $this->projectionNames !== [] || $this->globalStreamProjectionNames !== [];
        $messagingConfiguration->registerServiceDefinition(
            ProjectionStateTableManager::class,
            new Definition(ProjectionStateTableManager::class, [
                ProjectionStateTableManager::DEFAULT_TABLE_NAME,
                $hasProjections && ! EventStoreKeptInMemory::isDecidedBy($extensionObjects),
                $consoleInvocationPrefix,
            ])
        );

        if ($this->partitionedProjectionNames !== [] && ! EventStoreKeptInMemory::isDecidedBy($extensionObjects)) {
            $messagingConfiguration->registerServiceDefinition(
                AggregateIdPartitionProvider::class,
                new Definition(AggregateIdPartitionProvider::class, [
                    new Reference(DbalEventStore::class),
                    new Reference(StreamTableRegistry::class),
                    $this->partitionedProjectionNames,
                ])
            );
        }

        if ($this->tagPartitionedProjectionNames !== [] && ! EventStoreKeptInMemory::isDecidedBy($extensionObjects)) {
            $tagConnections = TagConnections::resolveFrom($extensionObjects);
            $messagingConfiguration->registerServiceDefinition(
                DbalTagPartitionProvider::class,
                new Definition(DbalTagPartitionProvider::class, [
                    new Reference(DbalEventStore::class),
                    new Definition(DbalTagIndex::class),
                    TagPartitionSource::definitionsFor($tagConnections, $consoleInvocationPrefix),
                    $tagConnections->connectionOfStream(StreamTableRegistry::DEFAULT_STREAM),
                    $this->tagPartitionedProjectionNames,
                ])
            );
        }

        if (EventStoreKeptInMemory::isDecidedBy($extensionObjects)) {
            $messagingConfiguration->registerServiceDefinition(
                InMemoryEventStoreStreamSource::class,
                new Definition(InMemoryEventStoreStreamSource::class, [
                    new Reference(InMemoryEventStore::class),
                    new Reference(StreamFilterRegistry::class),
                    new Reference(EventMapper::class),
                    $this->tagPartitionedProjectionNames,
                ])
            );
            $messagingConfiguration->registerServiceDefinition(
                InMemoryTagPartitionProvider::class,
                new Definition(InMemoryTagPartitionProvider::class, [
                    new Reference(InMemoryEventStore::class),
                    $this->tagPartitionedProjectionNames,
                ])
            );
        }

        if (! EventStoreKeptInMemory::isDecidedBy($extensionObjects)) {
            $this->registerGlobalStreamSource($messagingConfiguration, $eventSourcingConfiguration);
            $this->registerAggregateStreamSource($messagingConfiguration);
            $this->registerDbalProjectionStateStorage($messagingConfiguration);
        }

        $this->registerV2StateGateways($messagingConfiguration);
    }

    private function registerDbalProjectionStateStorage(Configuration $messagingConfiguration): void
    {
        $hasProjections = $this->projectionNames !== [] || $this->globalStreamProjectionNames !== [];
        if (! $hasProjections) {
            return;
        }

        ConnectionUsedByEcotone::declareIn($messagingConfiguration, DbalConnectionReference::DEFAULT);
        $messagingConfiguration->registerServiceDefinition(
            DbalProjectionStateStorage::class,
            new Definition(DbalProjectionStateStorage::class, [
                new Reference(DbalConnectionReference::DEFAULT),
                new Reference(ProjectionStateTableManager::class),
                new Reference(ProjectionStateSharedByTenants::class),
            ])
        );
    }

    private function registerGlobalStreamSource(Configuration $messagingConfiguration, EventSourcingConfiguration $eventSourcingConfiguration): void
    {
        if ($this->globalStreamProjectionNames === []) {
            return;
        }

        $messagingConfiguration->registerServiceDefinition(
            EventStoreGlobalStreamSource::class,
            new Definition(EventStoreGlobalStreamSource::class, [
                new Reference(DbalEventStore::class),
                new Reference(EcotoneClockInterface::class),
                new Reference(StreamTableRegistry::class),
                new Reference(StreamFilterRegistry::class),
                new Reference(TablesReadUnderSeveralReferenceNames::class),
                $this->globalStreamProjectionNames,
                $eventSourcingConfiguration->getGapTrackingMaxPositionsBehind(),
                $eventSourcingConfiguration->getGapTrackingCutOffAfter()->getDefinition(),
            ])
        );
    }

    private function registerAggregateStreamSource(Configuration $messagingConfiguration): void
    {
        if ($this->partitionedProjectionNames === []) {
            return;
        }

        $messagingConfiguration->registerServiceDefinition(
            EventStoreAggregateStreamSource::class,
            new Definition(EventStoreAggregateStreamSource::class, [
                new Reference(EventStoreReference::EVENT_STORE_INSTANCE),
                new Reference(StreamFilterRegistry::class),
                new Reference(EventSerializer::class),
                $this->partitionedProjectionNames,
            ])
        );
    }

    private function registerV2StateGateways(Configuration $messagingConfiguration): void
    {
        if ($this->v2StateGateways === []) {
            return;
        }

        $messagingConfiguration->registerServiceDefinition(
            ProjectionStateHandler::class,
            new Definition(ProjectionStateHandler::class, [
                new Reference(ProjectionRegistry::class),
            ])
        );

        $handlerChannel = 'projection_v2_get_state';

        $messagingConfiguration->registerMessageHandler(
            MessageProcessorActivatorBuilder::createForMethod(
                ProjectionStateHandler::class,
                InterfaceToCallReference::create(ProjectionStateHandler::class, 'getProjectionState')
            )
            ->withMethodParameterConverters([
                HeaderBuilder::create('projectionName', 'ecotone.projectionV2.state.projectionName'),
                HeaderBuilder::createOptional('aggregateId', 'ecotone.projectionV2.state.aggregateId'),
                HeaderBuilder::createOptional('streamName', 'ecotone.projectionV2.state.streamName'),
                HeaderBuilder::createOptional('aggregateType', 'ecotone.projectionV2.state.aggregateType'),
                HeaderBuilder::createOptional('partitionKey', 'ecotone.projectionV2.state.partitionKey'),
            ])
            ->withInputChannelName($handlerChannel)
        );

        foreach ($this->v2StateGateways as $gateway) {
            $parameterConverters = [
                GatewayHeaderValueBuilder::create(
                    'ecotone.projectionV2.state.projectionName',
                    $gateway['projectionName']
                ),
            ];

            if ($gateway['aggregateIdParam'] !== null && $gateway['partitionedByTag']) {
                $parameterConverters[] = GatewayHeaderBuilder::create(
                    $gateway['aggregateIdParam'],
                    'ecotone.projectionV2.state.partitionKey'
                );
            } elseif ($gateway['aggregateIdParam'] !== null) {
                $parameterConverters[] = GatewayHeaderBuilder::create(
                    $gateway['aggregateIdParam'],
                    'ecotone.projectionV2.state.aggregateId'
                );
                $parameterConverters[] = GatewayHeaderValueBuilder::create(
                    'ecotone.projectionV2.state.streamName',
                    $gateway['streamName']
                );
                $parameterConverters[] = GatewayHeaderValueBuilder::create(
                    'ecotone.projectionV2.state.aggregateType',
                    $gateway['aggregateType']
                );
            }

            $messagingConfiguration->registerGatewayBuilder(
                GatewayProxyBuilder::create(
                    $gateway['className'],
                    $gateway['className'],
                    $gateway['methodName'],
                    $handlerChannel
                )->withParameterConverters($parameterConverters)
            );
        }
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        $eventSourcingConfiguration = ExtensionObjectResolver::resolveUnique(EventSourcingConfiguration::class, $serviceExtensions, EventSourcingConfiguration::createWithDefaults());
        $extensions = [];

        $extensions[] = new DbalTableManagerReference(ProjectionStateTableManager::class);

        $eventStreamingChannelAdapters = ExtensionObjectResolver::resolve(EventStreamingChannelAdapter::class, $serviceExtensions);

        if (($this->projectionNames || $eventStreamingChannelAdapters) && ! EventStoreKeptInMemory::isDecidedBy($serviceExtensions)) {
            $extensions[] = new ProjectionStateStorageReference(DbalProjectionStateStorage::class);
        }

        if ($this->partitionedProjectionNames !== [] && ! EventStoreKeptInMemory::isDecidedBy($serviceExtensions)) {
            $extensions[] = new PartitionProviderReference(AggregateIdPartitionProvider::class, $this->partitionedProjectionNames);
        }

        if ($this->tagPartitionedProjectionNames !== [] && ! EventStoreKeptInMemory::isDecidedBy($serviceExtensions)) {
            $extensions[] = new PartitionProviderReference(DbalTagPartitionProvider::class, $this->tagPartitionedProjectionNames);
        }

        if (EventStoreKeptInMemory::isDecidedBy($serviceExtensions)) {
            $extensions[] = new StreamSourceReference(InMemoryEventStoreStreamSource::class);
            $extensions[] = new ProjectionStateStorageReference(InMemoryProjectionStateStorage::class);
            if ($this->tagPartitionedProjectionNames !== []) {
                $extensions[] = new PartitionProviderReference(InMemoryTagPartitionProvider::class, $this->tagPartitionedProjectionNames);
            }
        }

        if (! EventStoreKeptInMemory::isDecidedBy($serviceExtensions)) {
            $globalStreamProjectionNames = array_unique([
                ...$this->globalStreamProjectionNames,
                ...array_map(fn (EventStreamingChannelAdapter $adapter) => $adapter->getProjectionName(), $eventStreamingChannelAdapters),
            ]);

            if ($globalStreamProjectionNames !== []) {
                $extensions[] = new StreamSourceReference(EventStoreGlobalStreamSource::class);
            }
            if ($this->partitionedProjectionNames !== []) {
                $extensions[] = new StreamSourceReference(EventStoreAggregateStreamSource::class);
            }
        }

        return $extensions;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::EVENT_SOURCING_PACKAGE;
    }
}
