<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Tracing;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\CommandHandler;
use Ecotone\Api\Attribute\EventHandler;
use Ecotone\Api\Attribute\InternalHandler;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Attribute\OrchestratorGateway;
use Ecotone\Api\Attribute\Polling;
use Ecotone\Api\Attribute\QueryHandler;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Dbal\ErrorCode\DbalTracingErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\Dbal\Tracing\FlowStepCompleted;
use Ecotone\Api\Dbal\Tracing\FlowTrackingConfiguration;
use Ecotone\Api\Dbal\Tracing\OnFlowStepCompleted;
use Ecotone\Api\Dbal\Tracing\TracingGateway;
use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Gateway\GatheredGroups;
use Ecotone\Api\Gateway\QueryBus;
use Ecotone\Api\Interceptor\Precedence;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Projecting\Projection;
use Ecotone\Api\Projecting\ProjectionFlush;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Dbal\Configuration\StorageKeptInMemory;
use Ecotone\Dbal\Database\DbalTableManagerReference;
use Ecotone\Dbal\Database\PulseTrackingTableManager;
use Ecotone\Dbal\Database\SpansTableManager;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\Dbal\Mcp\McpTracesTool;
use Ecotone\Dbal\Pulse\Tracking\DbalTrackingStore;
use Ecotone\Dbal\Pulse\Tracking\GatheredProjectionRunGroups;
use Ecotone\Dbal\Pulse\Tracking\InMemoryTrackingStore;
use Ecotone\Dbal\Pulse\Tracking\NoProjectionRunGroups;
use Ecotone\Dbal\Pulse\Tracking\ProjectionRunGroups;
use Ecotone\Dbal\Pulse\Tracking\PulseProjectionActions;
use Ecotone\Dbal\Pulse\Tracking\PulseTrackings;
use Ecotone\Dbal\Pulse\Tracking\TrackingStore;
use Ecotone\Dbal\Recoverability\InMemoryDeadLetterStore;
use Ecotone\Dbal\Tracing\Pulse\PulseTraceQueries;
use Ecotone\Dbal\Tracing\Pulse\PulseTracesNotConfigured;
use Ecotone\Dbal\Tracing\Pulse\PulseTracing;
use Ecotone\Dbal\Tracing\Pulse\PulseTracingStorage;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Mcp\McpToolRegistration;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\ConsoleCommandConfiguration;
use Ecotone\Messaging\Config\ConsoleInvocationResolver;
use Ecotone\Messaging\Config\Container\AttributeDefinition;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\Gateway\GatewayProxyBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeaderBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeadersBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayPayloadBuilder;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptorBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\AllHeadersBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\HeaderBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\ReferenceBuilder;
use Ecotone\Messaging\Handler\ServiceActivator\MessageProcessorActivatorBuilder;
use Ecotone\Messaging\Handler\Type;
use Ecotone\Messaging\MessageConverter\DefaultHeaderMapper;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Modelling\MessageHandling\Distribution\DistributedMessageHandler;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseFeature;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseRequestBodyBuilder;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseSnapshot;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseSnapshotSectionRegistration;
use Ecotone\Projecting\Config\ProjectionRuns;
use Ecotone\Projecting\ProjectionOperationEndpoint;
use Ecotone\Projecting\ProjectionOperations;
use Ecotone\Projecting\ProjectionRegistry;
use Ecotone\Projecting\ProjectionRun;
use Ecotone\Tracing\Config\SpanRecorderReference;
use Ecotone\Tracing\Tracer;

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
 */
#[ModuleAnnotation]
final class DbalTracingModule extends NoExternalConfigurationModule implements AnnotationModule
{
    private const REMOVE_EXPIRED_TRACES_CHANNEL = 'ecotone.tracing.removeExpiredTraces';
    private const USER_MESSAGE_GATEWAYS_POINTCUT = MessageGateway::class . '&&not(' . CommandBus::class . ')&&not(' . EventBus::class . ')&&not(' . QueryBus::class . ')';
    private const FAILED_ATTEMPT_RECORDING_PRECEDENCE = Precedence::ERROR_CHANNEL_PRECEDENCE - 1;

    /**
     * @param string[] $flowStepCompletedSubscribers
     * @param array<array{attribute: string, notification: string, class: string, method: string}> $subscriberMethods
     * @param string[] $pollingProjectionNames
     * @param array<string, string[]> $destinationsByClass
     */
    private function __construct(
        private array $flowStepCompletedSubscribers,
        private array $subscriberMethods,
        private array $pollingProjectionNames,
        private array $destinationsByClass,
        private array $projectionRuns,
    ) {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self(
            self::placementsOf($annotationRegistrationService, OnFlowStepCompleted::class),
            self::subscriberMethodsOf($annotationRegistrationService, OnFlowStepCompleted::class, FlowStepCompleted::class),
            self::pollingProjectionNames($annotationRegistrationService),
            self::destinationsByClass($annotationRegistrationService),
            array_map(static fn (ProjectionRun $run): array => ['projectionName' => $run->projectionName, 'operation' => $run->operation], ProjectionRuns::fromAnnotations($annotationRegistrationService)),
        );
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $flowTracking = self::flowTrackingOf($extensionObjects);
        $this->refuseMisconfiguredFlowTracking($messagingConfiguration, $flowTracking);
        $this->refuseSubscribersThatCannotReceiveTheirNotification($interfaceToCallRegistry);
        $connectionReference = self::connectionReferenceOf($extensionObjects);
        $consoleInvocationPrefix = ConsoleInvocationResolver::resolveConsolePrefix(ExtensionObjectResolver::resolveUnique(BootstrapConfiguration::class, $extensionObjects, BootstrapConfiguration::createWithDefaults()));
        $storesOnDatabase = $flowTracking !== null && ! StorageKeptInMemory::resolvedFrom($extensionObjects)->flowTracking;
        $messagingConfiguration->registerServiceDefinition(
            SpansTableManager::class,
            new Definition(SpansTableManager::class, [SpansTableManager::DEFAULT_TABLE, $storesOnDatabase, $consoleInvocationPrefix, $connectionReference])
        );
        $pulseConfigured = ExtensionObjectResolver::resolve(PulseConfiguration::class, $extensionObjects) !== [];
        $serviceName = ExtensionObjectResolver::resolveUnique(ServiceConfiguration::class, $extensionObjects, ServiceConfiguration::createWithDefaults())->serviceName;
        $messagingConfiguration->registerServiceDefinition(
            PulseTrackingTableManager::class,
            new Definition(PulseTrackingTableManager::class, [PulseTrackingTableManager::DEFAULT_TABLE, $pulseConfigured && ! StorageKeptInMemory::resolvedFrom($extensionObjects)->flowTracking, $consoleInvocationPrefix, $connectionReference])
        );
        if ($pulseConfigured) {
            $this->registerPulseRebuildTracking($messagingConfiguration, $interfaceToCallRegistry, $extensionObjects, $flowTracking, $serviceName, $connectionReference);
        }
        if ($flowTracking === null) {
            if ($pulseConfigured) {
                $this->registerPulseTraceQueries($messagingConfiguration, $interfaceToCallRegistry, PulseTracesNotConfigured::class, new Definition(PulseTracesNotConfigured::class, [$serviceName]), 'refuse', 'refuse');
            }
            $messagingConfiguration->registerServiceDefinition(FlowTrackingScope::class, new Definition(UntrackedFlowScope::class));
            self::registerTracingGateway($messagingConfiguration, UnavailableTracingGateway::class, new Definition(UnavailableTracingGateway::class, ['TracingGateway needs flow tracking, which records every flow and decides when it is complete. Register FlowTrackingConfiguration::createWithDefaults() from a #[ServiceContext] method.'], 'withoutFlowTracking'));

            return;
        }

        $messagingConfiguration->registerServiceDefinition(
            TraceStore::class,
            $storesOnDatabase
                ? new Definition(DbalTraceStore::class, [CachedConnectionFactory::registerIn($messagingConfiguration, $connectionReference, DbalReconnectableConnectionFactory::definitionFor($connectionReference)), new Reference(SpansTableManager::class)])
                : new Definition(InMemoryTraceStore::class)
        );
        $messagingConfiguration->registerServiceDefinition(
            StoringSpanRecorder::class,
            new Definition(StoringSpanRecorder::class, [
                new Reference(TraceStore::class),
                $flowTracking->notifications && $this->flowStepCompletedSubscribers !== [],
                ! $flowTracking->everyFlowTracked,
            ])
        );
        $messagingConfiguration->registerServiceDefinition(
            TraceRecordingInterceptor::class,
            new Definition(TraceRecordingInterceptor::class, [new Reference(StoringSpanRecorder::class), new Reference(Tracer::class), new Reference(MessagingEntrypointService::class), new Reference(LoggingGateway::class)])
        );
        $messagingConfiguration->registerServiceDefinition(FlowTrackingScope::class, new Reference(TraceRecordingInterceptor::class));
        foreach (['publishAfterCommit' => Precedence::TRACE_PUBLICATION_PRECEDENCE, 'recordUnitOfWork' => Precedence::TRACE_RECORDING_PRECEDENCE] as $method => $precedence) {
            $messagingConfiguration->registerAroundMethodInterceptor(
                AroundInterceptorBuilder::create(
                    TraceRecordingInterceptor::class,
                    $interfaceToCallRegistry->getFor(TraceRecordingInterceptor::class, $method),
                    $precedence,
                    CommandBus::class . '||' . EventBus::class . '||' . QueryBus::class . '||' . DistributedBus::class . '||' . AsynchronousRunningEndpoint::class . '||' . OrchestratorGateway::class . '||' . ProjectionOperationEndpoint::class . '||(' . self::USER_MESSAGE_GATEWAYS_POINTCUT . ')'
                )
            );
        }
        $messagingConfiguration->registerAroundMethodInterceptor(
            AroundInterceptorBuilder::create(
                TraceRecordingInterceptor::class,
                $interfaceToCallRegistry->getFor(TraceRecordingInterceptor::class, 'recordFailedAttemptHandedToErrorChannel'),
                self::FAILED_ATTEMPT_RECORDING_PRECEDENCE,
                AsynchronousRunningEndpoint::class
            )
        );
        $messagingConfiguration->registerAroundMethodInterceptor(
            AroundInterceptorBuilder::create(
                TraceRecordingInterceptor::class,
                $interfaceToCallRegistry->getFor(TraceRecordingInterceptor::class, 'recordProjectionBatch'),
                Precedence::TRACE_RECORDING_PRECEDENCE,
                ProjectionFlush::class
            )
        );
        if ($pulseConfigured) {
            $messagingConfiguration->registerAroundMethodInterceptor(
                AroundInterceptorBuilder::create(
                    TraceRecordingInterceptor::class,
                    $interfaceToCallRegistry->getFor(TraceRecordingInterceptor::class, 'keepPulseRequestOutOfFlowTracking'),
                    Precedence::TRACE_RECORDING_PRECEDENCE,
                    DistributedMessageHandler::class
                )
            );
        }
        if ($flowTracking->notifications) {
            $messagingConfiguration->registerMessageChannel(SimpleMessageChannelBuilder::createPublishSubscribeChannel(OnFlowStepCompleted::CHANNEL));
        }
        if ($flowTracking->tracingGateway) {
            $multiTenancy = StorageKeptInMemory::resolvedFrom($extensionObjects)->flowTracking ? null : self::multiTenancyWithoutDefaultConnectionOf($extensionObjects);
            self::registerTracingGateway($messagingConfiguration, StoredTracingGateway::class, new Definition(StoredTracingGateway::class, [
                new Reference(TraceStore::class),
                new Reference(EcotoneClockInterface::class),
                $this->pollingProjectionNames,
                $this->destinationsByClass,
                $multiTenancy?->tenantHeaderName,
                $multiTenancy === null ? null : (string) array_key_first($multiTenancy->tenantToConnectionMapping),
            ]));
        } else {
            self::registerTracingGateway($messagingConfiguration, UnavailableTracingGateway::class, new Definition(UnavailableTracingGateway::class, ['TracingGateway is turned off by FlowTrackingConfiguration::withTracingGateway(false). Remove that call to ask whether a flow completed.'], 'turnedOff'));
        }
        if ($pulseConfigured) {
            $messagingConfiguration->registerServiceDefinition(PulseTracing::class, new Definition(PulseTracing::class, [new Reference(TraceStore::class)]));
            $messagingConfiguration->registerServiceDefinition(PulseTracingStorage::class, new Definition(PulseTracingStorage::class, [StorageKeptInMemory::resolvedFrom($extensionObjects)->flowTracking, intdiv($flowTracking->retention->inMilliseconds(), 1000)]));
            $this->registerPulseTraceQueries($messagingConfiguration, $interfaceToCallRegistry, PulseTraceQueries::class, new Definition(PulseTraceQueries::class, [new Reference(TraceStore::class), $serviceName]), 'list', 'trace');
        }
        if ($messagingConfiguration->isRunningForEnterpriseLicence()) {
            $messagingConfiguration->registerServiceDefinition(McpTracesTool::class, new Definition(McpTracesTool::class, [new Reference(TraceStore::class), new Definition(PulseTracing::class, [new Reference(TraceStore::class)]), $serviceName]));
        }
        $messagingConfiguration->registerServiceDefinition(
            ExpiredTraceRemover::class,
            new Definition(ExpiredTraceRemover::class, [new Reference(TraceStore::class), new Reference(EcotoneClockInterface::class), $flowTracking->retention->inMilliseconds(), $flowTracking->removalBatchSize])
        );
        $messagingConfiguration
            ->registerMessageHandler(MessageProcessorActivatorBuilder::createForMethod(ExpiredTraceRemover::class, 'removeExpiredTraces')->withInputChannelName(self::REMOVE_EXPIRED_TRACES_CHANNEL)->withEndpointAnnotations([new AttributeDefinition(WithoutDatabaseTransaction::class)]))
            ->registerConsoleCommand(ConsoleCommandConfiguration::create(self::REMOVE_EXPIRED_TRACES_CHANNEL, 'ecotone:tracing:remove-expired-traces', [], 'Removes tracked flows older than the configured retention'));
    }

    /**
     * @param object[] $extensionObjects
     */
    private function registerPulseRebuildTracking(Configuration $messagingConfiguration, InterfaceToCallRegistry $interfaceToCallRegistry, array $extensionObjects, ?FlowTrackingConfiguration $flowTracking, string $serviceName, string $connectionReference): void
    {
        $storesOnDatabase = ! StorageKeptInMemory::resolvedFrom($extensionObjects)->flowTracking;
        $messagingConfiguration->registerServiceDefinition(
            TrackingStore::class,
            $storesOnDatabase
                ? new Definition(DbalTrackingStore::class, [CachedConnectionFactory::registerIn($messagingConfiguration, $connectionReference, DbalReconnectableConnectionFactory::definitionFor($connectionReference)), new Reference(PulseTrackingTableManager::class)])
                : new Definition(InMemoryTrackingStore::class)
        );
        $deadLettersReference = PulseTrackings::class . '.dead_letters';
        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $extensionObjects, DbalConfiguration::createWithDefaults());
        $messagingConfiguration->registerServiceDefinition(
            $deadLettersReference,
            $dbalConfiguration->deadLetterEnabled
                ? new Reference(DbalDeadLetterBuilder::storeReferenceFor(DeadLetterGateway::class))
                : new Definition(InMemoryDeadLetterStore::class, [DefaultHeaderMapper::createAllHeadersMapping(), Reference::to(ConversionService::REFERENCE_NAME), Reference::to(MessageBuilder::class)])
        );
        $messagingConfiguration->registerServiceDefinition(
            ProjectionRunGroups::class,
            $this->projectionRuns === []
                ? new Definition(NoProjectionRunGroups::class)
                : new Definition(GatheredProjectionRunGroups::class, [new Reference(GatheredGroups::class), $this->projectionRuns])
        );
        $messagingConfiguration->registerServiceDefinition(
            PulseTrackings::class,
            new Definition(PulseTrackings::class, [new Reference(TrackingStore::class), new Reference(ProjectionRunGroups::class), new Reference($deadLettersReference), new Reference(EcotoneClockInterface::class), $serviceName])
        );
        $messagingConfiguration->registerServiceDefinition(
            PulseProjectionActions::class,
            new Definition(PulseProjectionActions::class, [new Reference(TrackingStore::class), new Reference(ProjectionRegistry::class), new Reference(ProjectionOperations::class), new Reference(EcotoneClockInterface::class)])
        );
        $sourceService = HeaderBuilder::createOptional('sourceService', DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME);
        $snapshot = ReferenceBuilder::create('snapshot', PulseSnapshot::class);
        $messagingConfiguration->registerMessageHandler(
            MessageProcessorActivatorBuilder::createForMethod(PulseProjectionActions::class, $interfaceToCallRegistry->getFor(PulseProjectionActions::class, 'rebuild'))
                ->withInputChannelName(PulseProjectionActions::ROUTING_KEY)
                ->withMethodParameterConverters([PulseRequestBodyBuilder::create('payload'), $sourceService, AllHeadersBuilder::createWith('headers'), $snapshot])
        );
        $messagingConfiguration->registerMessageHandler(
            MessageProcessorActivatorBuilder::createForMethod(PulseProjectionActions::class, $interfaceToCallRegistry->getFor(PulseProjectionActions::class, 'backfill'))
                ->withInputChannelName(PulseProjectionActions::BACKFILL_ROUTING_KEY)
                ->withMethodParameterConverters([PulseRequestBodyBuilder::create('payload'), $sourceService, AllHeadersBuilder::createWith('headers'), $snapshot])
        );
        $messagingConfiguration->registerMessageHandler(
            MessageProcessorActivatorBuilder::createForMethod(PulseTrackings::class, $interfaceToCallRegistry->getFor(PulseTrackings::class, 'list'))
                ->withInputChannelName(PulseTrackings::ROUTING_KEY)
                ->withMethodParameterConverters([PulseRequestBodyBuilder::create('payload'), $sourceService, AllHeadersBuilder::createWith('headers'), HeaderBuilder::createOptional('queryId', PulseTrackings::QUERY_ID_HEADER), $snapshot])
        );
    }

    private function registerPulseTraceQueries(Configuration $messagingConfiguration, InterfaceToCallRegistry $interfaceToCallRegistry, string $serviceClass, Definition $service, string $listMethod, string $traceMethod): void
    {
        $messagingConfiguration->registerServiceDefinition($serviceClass, $service);
        $sourceService = HeaderBuilder::createOptional('sourceService', DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME);
        $snapshot = ReferenceBuilder::create('snapshot', PulseSnapshot::class);
        $queryId = HeaderBuilder::createOptional('queryId', PulseTraceQueries::QUERY_ID_HEADER);
        $converters = $serviceClass === PulseTracesNotConfigured::class ? [$sourceService, $snapshot] : [PulseRequestBodyBuilder::create('payload'), $sourceService, AllHeadersBuilder::createWith('headers'), $queryId, $snapshot];
        foreach ([PulseTraceQueries::LIST_ROUTING_KEY => $listMethod, PulseTraceQueries::TRACE_ROUTING_KEY => $traceMethod] as $channel => $method) {
            $messagingConfiguration->registerMessageHandler(
                MessageProcessorActivatorBuilder::createForMethod($serviceClass, $interfaceToCallRegistry->getFor($serviceClass, $method))
                    ->withInputChannelName($channel)
                    ->withMethodParameterConverters($converters)
            );
        }
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        $connectionReference = self::connectionReferenceOf($serviceExtensions);
        $extensions = [
            new DbalTableManagerReference(SpansTableManager::class, $connectionReference),
            new DbalTableManagerReference(PulseTrackingTableManager::class, $connectionReference),
        ];
        $flowTracking = self::flowTrackingOf($serviceExtensions);
        if (ExtensionObjectResolver::resolve(PulseConfiguration::class, $serviceExtensions) !== []) {
            $storage = StorageKeptInMemory::resolvedFrom($serviceExtensions)->flowTracking ? 'in memory' : 'database, connection ' . $connectionReference;
            $extensions[] = new PulseFeature(
                package: ModulePackageList::DBAL_PACKAGE,
                name: 'Flow tracking',
                enabled: $flowTracking !== null,
                settings: $flowTracking === null ? [] : [
                    'Tracked flows' => $flowTracking->everyFlowTracked ? 'every flow' : 'flows that arrive with a traceparent or tracingId header',
                    'Retention' => PulseFeature::durationOf($flowTracking->retention->inMilliseconds()),
                    'Storage' => $storage,
                    'Notifications' => PulseFeature::onOff($flowTracking->notifications),
                    'Tracing gateway' => PulseFeature::onOff($flowTracking->tracingGateway),
                ],
                handlers: [],
                hint: $flowTracking === null
                    ? 'Flows are not recorded, so the Traces page has nothing to show for this service and a trace of another service stops where it reaches this one. Ecotone has built-in tracing: register FlowTrackingConfiguration::createWithDefaults() to record, in the service\'s own database, every flow that arrives with a traceparent or tracingId header, and withEveryFlowTracked(true) to record every flow.'
                    : sprintf('%s this service handles is recorded step by step (%s) and kept for %s, so the Traces page shows each run with its timing, its failures and the services it crossed.', $flowTracking->everyFlowTracked ? 'Every flow' : 'Every flow that starts with a traceparent or tracingId header (a consumer continues only flows a tracking service started)', $storage, PulseFeature::durationOf($flowTracking->retention->inMilliseconds())),
                configuration: 'FlowTrackingConfiguration::createWithDefaults()',
            );
        }
        if ($flowTracking !== null) {
            $extensions[] = new SpanRecorderReference(StoringSpanRecorder::class);
            $extensions[] = new McpToolRegistration(McpTracesTool::class);
            if (ExtensionObjectResolver::resolve(PulseConfiguration::class, $serviceExtensions) !== []) {
                $extensions[] = new PulseSnapshotSectionRegistration(sectionName: 'tracing', serviceReference: PulseTracingStorage::class, tenantScoped: false);
                $extensions[] = new PulseSnapshotSectionRegistration(sectionName: 'tracing', serviceReference: PulseTracing::class, tenantScoped: true);
            }
        }

        return $extensions;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }

    /**
     * @param object[] $extensionObjects
     */
    private static function flowTrackingOf(array $extensionObjects): ?FlowTrackingConfiguration
    {
        $configurations = ExtensionObjectResolver::resolve(FlowTrackingConfiguration::class, $extensionObjects);
        if (count($configurations) > 1) {
            throw ConfigurationException::create(sprintf('FlowTrackingConfiguration was registered %d times, so it is not clear which settings apply. Register it once, from one #[ServiceContext] method, chaining every setting on it: FlowTrackingConfiguration::createWithDefaults()->withRetention(...)->withNotifications(...).', count($configurations)), DbalTracingErrorCode::FlowTrackingConfigurationRegisteredMoreThanOnce);
        }

        return $configurations[0] ?? null;
    }

    private function refuseMisconfiguredFlowTracking(Configuration $messagingConfiguration, ?FlowTrackingConfiguration $flowTracking): void
    {
        $subscribers = $this->flowStepCompletedSubscribers;
        $enterpriseUsages = [...($flowTracking !== null ? ['FlowTrackingConfiguration'] : []), ...$subscribers];
        if ($enterpriseUsages !== [] && ! $messagingConfiguration->isRunningForEnterpriseLicence()) {
            throw LicensingException::create(sprintf(
                '%s %s an Ecotone Enterprise licence. Remove %s to run without one.',
                implode(' and ', $enterpriseUsages),
                count($enterpriseUsages) === 1 ? 'requires' : 'require',
                count($enterpriseUsages) === 1 ? 'it' : 'them',
            ), LicenceErrorCode::FlowTracking);
        }
        if ($subscribers === []) {
            return;
        }
        if ($flowTracking === null) {
            throw ConfigurationException::create(implode(', ', $subscribers) . ' needs flow tracking, which records the steps of every flow. Register FlowTrackingConfiguration::createWithDefaults() from a #[ServiceContext] method.', DbalTracingErrorCode::FlowStepSubscriberWithoutFlowTracking);
        }
        if (! $flowTracking->notifications) {
            throw ConfigurationException::create(implode(', ', $subscribers) . ' would never be called, because FlowTrackingConfiguration::withNotifications(false) turned notifications off. Remove that call, or remove the attribute.', DbalTracingErrorCode::FlowStepSubscriberWithNotificationsOff);
        }
    }

    private function refuseSubscribersThatCannotReceiveTheirNotification(InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        foreach ($this->subscriberMethods as $subscriber) {
            $interfaceToCall = $interfaceToCallRegistry->getFor($subscriber['class'], $subscriber['method']);
            if ($interfaceToCall->hasNoParameters()) {
                continue;
            }
            $declaredType = $interfaceToCall->getFirstParameter()->getTypeDescriptor();
            if ($declaredType->acceptType(Type::create($subscriber['notification']))) {
                continue;
            }

            throw ConfigurationException::create(sprintf(
                '%s on %s::%s is passed a %s as its first parameter, but declares it as %s, so every notification would fail. Declare that parameter as %s.',
                $subscriber['attribute'],
                $subscriber['class'],
                $subscriber['method'],
                $subscriber['notification'],
                $declaredType->toString(),
                $subscriber['notification'],
            ), DbalTracingErrorCode::FlowStepSubscriberParameterTypeMismatch);
        }
    }

    /**
     * @return array<array{attribute: string, notification: string, class: string, method: string}>
     */
    private static function subscriberMethodsOf(AnnotationFinder $annotationFinder, string $attributeClassName, string $notificationClassName): array
    {
        $subscribers = [];
        foreach ($annotationFinder->findAnnotatedMethods($attributeClassName) as $annotatedMethod) {
            $subscribers[] = [
                'attribute' => '#[' . substr((string) strrchr('\\' . $attributeClassName, '\\'), 1) . ']',
                'notification' => $notificationClassName,
                'class' => $annotatedMethod->getClassName(),
                'method' => $annotatedMethod->getMethodName(),
            ];
        }

        return $subscribers;
    }

    private static function registerTracingGateway(Configuration $messagingConfiguration, string $serviceClass, Definition $service): void
    {
        $messagingConfiguration->registerServiceDefinition($serviceClass, $service);
        foreach ([
            'isCompletedFor' => [GatewayPayloadBuilder::create('tracingId'), GatewayHeaderBuilder::create('destination', StoredTracingGateway::DESTINATION_HEADER), GatewayHeadersBuilder::create('metadata')],
            'isCompletedWithin' => [GatewayPayloadBuilder::create('tracingId'), GatewayHeaderBuilder::create('timeout', StoredTracingGateway::TIMEOUT_HEADER), GatewayHeaderBuilder::create('destination', StoredTracingGateway::DESTINATION_HEADER), GatewayHeadersBuilder::create('metadata')],
            'fetchFlow' => [GatewayPayloadBuilder::create('tracingId'), GatewayHeadersBuilder::create('metadata')],
        ] as $method => $parameterConverters) {
            $channel = 'ecotone.tracing.gateway.' . $method;
            $messagingConfiguration
                ->registerMessageHandler(MessageProcessorActivatorBuilder::createForMethod($serviceClass, $method)->withInputChannelName($channel))
                ->registerGatewayBuilder(GatewayProxyBuilder::create(TracingGateway::class, TracingGateway::class, $method, $channel)->withParameterConverters($parameterConverters));
        }
    }

    /**
     * @param object[] $extensionObjects
     */
    private static function connectionReferenceOf(array $extensionObjects): string
    {
        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $extensionObjects, DbalConfiguration::createWithDefaults());

        return $dbalConfiguration->defaultConnectionReferenceNames[0] ?? DbalConnectionReference::DEFAULT;
    }

    /**
     * @param object[] $extensionObjects
     */
    private static function multiTenancyWithoutDefaultConnectionOf(array $extensionObjects): ?MultiTenantConfiguration
    {
        foreach (ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects) as $multiTenantConfiguration) {
            if ($multiTenantConfiguration->getReferenceName() === self::connectionReferenceOf($extensionObjects) && $multiTenantConfiguration->defaultConnectionName === null) {
                return $multiTenantConfiguration;
            }
        }

        return null;
    }

    /**
     * @return array<string, string[]>
     */
    private static function destinationsByClass(AnnotationFinder $annotationFinder): array
    {
        $destinations = [];
        foreach ([CommandHandler::class, EventHandler::class, QueryHandler::class, InternalHandler::class] as $handlerAttribute) {
            foreach ($annotationFinder->findAnnotatedMethods($handlerAttribute) as $annotatedMethod) {
                $destinations[$annotatedMethod->getClassName()][] = $annotatedMethod->getAnnotationForMethod()->getEndpointId();
            }
        }
        foreach ($annotationFinder->findAnnotatedClasses(Projection::class) as $projectionClass) {
            $destinations[$projectionClass] = [$annotationFinder->getAttributeForClass($projectionClass, Projection::class)->name];
        }

        return array_map(fn (array $classDestinations): array => array_values(array_unique($classDestinations)), $destinations);
    }

    /**
     * @return string[]
     */
    private static function pollingProjectionNames(AnnotationFinder $annotationFinder): array
    {
        $names = [];
        foreach ($annotationFinder->findAnnotatedClasses(Projection::class) as $projectionClass) {
            if ($annotationFinder->findAttributeForClass($projectionClass, Polling::class) !== null) {
                $names[] = $annotationFinder->getAttributeForClass($projectionClass, Projection::class)->name;
            }
        }

        return $names;
    }

    /**
     * @return string[]
     */
    private static function placementsOf(AnnotationFinder $annotationFinder, string $attributeClassName): array
    {
        $placements = [];
        foreach ($annotationFinder->findAnnotatedMethods($attributeClassName) as $annotatedMethod) {
            $placements[] = '#[' . substr((string) strrchr('\\' . $attributeClassName, '\\'), 1) . '] on ' . $annotatedMethod->getClassName() . '::' . $annotatedMethod->getMethodName();
        }

        return $placements;
    }
}
