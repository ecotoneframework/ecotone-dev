<?php

namespace Ecotone\Dbal\Recoverability;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalDeadLetterBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\Gateway\DeadLetterGateway;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Dbal\Configuration\CustomDeadLetterGateway;
use Ecotone\Dbal\Configuration\StorageKeptInMemory;
use Ecotone\Dbal\Database\DbalTableManagerReference;
use Ecotone\Dbal\Database\DeadLetterTableManager;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\Dbal\Mcp\McpDeadLettersOfTenant;
use Ecotone\Dbal\Mcp\McpDeadLettersTool;
use Ecotone\Dbal\Mcp\McpMultiTenantDeadLettersTool;
use Ecotone\Dbal\Recoverability\Partition\PartitionDeadLetterRegistration;
use Ecotone\Dbal\Recoverability\Pulse\PulseDeadLetterActions;
use Ecotone\Dbal\Recoverability\Pulse\PulseDeadLetters;
use Ecotone\Dbal\Recoverability\Pulse\PulseDeadLettersNotConfigured;
use Ecotone\Dbal\Recoverability\Pulse\PulseDeadLetterStatus;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Mcp\McpFlowGraph;
use Ecotone\Mcp\McpFlowTool;
use Ecotone\Mcp\McpToolRegistration;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ConsoleCommandModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConsoleInvocationResolver;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\InterfaceToCallReference;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\Gateway\GatewayProxyBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeaderBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayPayloadBuilder;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\AllHeadersBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\HeaderBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\ReferenceBuilder;
use Ecotone\Messaging\Handler\Recoverability\RetryRunner;
use Ecotone\Messaging\Handler\ServiceActivator\MessageProcessorActivatorBuilder;
use Ecotone\Messaging\MessageConverter\DefaultHeaderMapper;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseRequestBodyBuilder;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseSnapshot;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseSnapshotSectionRegistration;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class DbalDeadLetterModule implements AnnotationModule
{
    public const HELP_COMMAND_NAME = 'ecotone:deadletter:help';
    public const LIST_COMMAND_NAME            = 'ecotone:deadletter:list';
    public const SHOW_COMMAND_NAME       = 'ecotone:deadletter:show';
    public const REPLAY_COMMAND_NAME     = 'ecotone:deadletter:replay';
    public const REPLAY_ALL_COMMAND_NAME = 'ecotone:deadletter:replay-all';
    public const DELETE_COMMAND_NAME     = 'ecotone:deadletter:delete';
    private const PULSE_REPLAY_CHANNEL = 'ecotone.pulse.dead_letter.replay';
    private const PULSE_DELETE_CHANNEL = 'ecotone.pulse.dead_letter.delete';

    private function __construct(private AnnotationFinder $annotationFinder)
    {
    }

    /**
     * @inheritDoc
     */
    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self($annotationRegistrationService);
    }

    /**
     * @inheritDoc
     */
    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $extensionObjects, DbalConfiguration::createWithDefaults());
        $serviceConfiguration = ExtensionObjectResolver::resolveUnique(ServiceConfiguration::class, $extensionObjects, ServiceConfiguration::createWithDefaults());
        $isDeadLetterEnabled = $dbalConfiguration->deadLetterEnabled;
        $customDeadLetterGateways = ExtensionObjectResolver::resolve(CustomDeadLetterGateway::class, $extensionObjects);
        $connectionFactoryReference     = $dbalConfiguration->getDeadLetterConnectionReference();
        $consoleInvocationPrefix = ConsoleInvocationResolver::resolveConsolePrefix(ExtensionObjectResolver::resolveUnique(BootstrapConfiguration::class, $extensionObjects, BootstrapConfiguration::createWithDefaults()));

        $messagingConfiguration->registerServiceDefinition(
            DeadLetterTableManager::class,
            new Definition(DeadLetterTableManager::class, [
                DbalDeadLetterStore::DEFAULT_DEAD_LETTER_TABLE,
                $isDeadLetterEnabled && ! StorageKeptInMemory::resolvedFrom($extensionObjects)->deadLetter,
                $consoleInvocationPrefix,
                $connectionFactoryReference,
                PartitionDeadLetterRegistration::isConfiguredBy($this->annotationFinder),
            ])
        );

        PartitionDeadLetterRegistration::register(
            configuration: $messagingConfiguration,
            annotationFinder: $this->annotationFinder,
            interfaceToCallRegistry: $interfaceToCallRegistry,
            extensionObjects: $extensionObjects,
            dbalConfiguration: $dbalConfiguration,
        );
        $holdsPartitions = PartitionDeadLetterRegistration::isConfiguredBy($this->annotationFinder);

        if (ExtensionObjectResolver::resolve(PulseConfiguration::class, $extensionObjects) !== []) {
            $this->registerPulseActions($messagingConfiguration, $interfaceToCallRegistry, $isDeadLetterEnabled, $serviceConfiguration->serviceName);
            $messagingConfiguration->registerServiceDefinition(PulseDeadLetterStatus::class, new Definition(PulseDeadLetterStatus::class, [$isDeadLetterEnabled]));
        }

        if (! $isDeadLetterEnabled) {
            return;
        }

        $messagingConfiguration->registerServiceDefinition(ReleasedDeadLetters::class, new Definition(ReleasedDeadLetters::class));
        $messagingConfiguration->registerServiceDefinition(DbalDeadLetterConsoleCommand::class, new Definition(DbalDeadLetterConsoleCommand::class));
        $this->registerOneTimeCommand('list', self::LIST_COMMAND_NAME, $messagingConfiguration, $interfaceToCallRegistry, 'Lists dead letter messages');
        $this->registerOneTimeCommand('show', self::SHOW_COMMAND_NAME, $messagingConfiguration, $interfaceToCallRegistry, 'Shows details of given dead letter message');
        $this->registerOneTimeCommand('replay', self::REPLAY_COMMAND_NAME, $messagingConfiguration, $interfaceToCallRegistry, 'Replays given dead letter message');
        $this->registerOneTimeCommand('replayAll', self::REPLAY_ALL_COMMAND_NAME, $messagingConfiguration, $interfaceToCallRegistry, 'Replays all dead letter messages');
        $this->registerOneTimeCommand('delete', self::DELETE_COMMAND_NAME, $messagingConfiguration, $interfaceToCallRegistry, 'Deletes given dead letter message');
        $this->registerOneTimeCommand('help', self::HELP_COMMAND_NAME, $messagingConfiguration, $interfaceToCallRegistry, 'Shows help for dead letter management commands');

        if (ExtensionObjectResolver::resolve(PulseConfiguration::class, $extensionObjects) !== []) {
            $messagingConfiguration->registerServiceDefinition(
                PulseDeadLetterActions::class,
                new Definition(PulseDeadLetterActions::class, [
                    Reference::to(DbalDeadLetterBuilder::storeReferenceFor(DeadLetterGateway::class)),
                    Reference::to(DeadLetterHandler::class . '.' . DeadLetterGateway::class),
                ])
            );
            $messagingConfiguration->registerServiceDefinition(
                PulseDeadLetters::class,
                new Definition(PulseDeadLetters::class, [Reference::to(DbalDeadLetterBuilder::storeReferenceFor(DeadLetterGateway::class))])
            );
        }

        if ($messagingConfiguration->isRunningForEnterpriseLicence()) {
            $deadLetterStore = Reference::to(DbalDeadLetterBuilder::storeReferenceFor(DeadLetterGateway::class));
            $tenancy = self::tenancyOf(extensionObjects: $extensionObjects, connectionReference: $connectionFactoryReference);
            $messagingConfiguration->registerServiceDefinition(McpDeadLettersTool::class, new Definition(McpDeadLettersTool::class, [
                $deadLetterStore,
                new Definition(PulseDeadLetters::class, [$deadLetterStore]),
                Reference::to(McpFlowGraph::class),
                Reference::to(McpFlowTool::class),
                $serviceConfiguration->serviceName,
            ]));
            if ($tenancy === null) {
                $messagingConfiguration->registerServiceDefinition(McpDeadLettersTool::TOOL_REFERENCE, Reference::to(McpDeadLettersTool::class));
            } else {
                $messagingConfiguration->registerServiceDefinition(McpDeadLettersTool::TOOL_REFERENCE, new Definition(McpMultiTenantDeadLettersTool::class, [
                    Reference::to(McpDeadLettersTool::class),
                    Reference::to(McpDeadLettersOfTenant::class),
                    $serviceConfiguration->serviceName,
                    array_map('strval', array_keys($tenancy->tenantToConnectionMapping)),
                ]));
                $messagingConfiguration
                    ->registerMessageHandler(
                        MessageProcessorActivatorBuilder::createForMethod(McpDeadLettersTool::class, $interfaceToCallRegistry->getFor(McpDeadLettersTool::class, 'answer'))
                            ->withInputChannelName(McpMultiTenantDeadLettersTool::TENANT_CHANNEL)
                    )
                    ->registerGatewayBuilder(
                        GatewayProxyBuilder::create(
                            referenceName: McpDeadLettersOfTenant::class,
                            interfaceName: McpDeadLettersOfTenant::class,
                            methodName: 'answer',
                            requestChannelName: McpMultiTenantDeadLettersTool::TENANT_CHANNEL,
                        )
                            ->withParameterConverters([
                                GatewayPayloadBuilder::create('arguments'),
                                GatewayHeaderBuilder::create('tenant', $tenancy->tenantHeaderName),
                            ])
                    );
            }
        }
        $this->registerGateway(referenceName: DeadLetterGateway::class, connectionFactoryReference: $connectionFactoryReference, storeChannelName: DbalDeadLetterBuilder::STORE_CHANNEL, isInMemory: StorageKeptInMemory::resolvedFrom($extensionObjects)->deadLetter, configuration: $messagingConfiguration, holdsPartitions: $holdsPartitions);
        foreach ($customDeadLetterGateways as $customDeadLetterGateway) {
            $referenceName = $customDeadLetterGateway->getGatewayReferenceName();
            $this->registerGateway(referenceName: $referenceName, connectionFactoryReference: $customDeadLetterGateway->getConnectionReferenceName(), storeChannelName: DbalDeadLetterBuilder::getChannelName($referenceName, DbalDeadLetterBuilder::STORE_CHANNEL), isInMemory: StorageKeptInMemory::resolvedFrom($extensionObjects)->deadLetter, configuration: $messagingConfiguration, holdsPartitions: false);
        }
    }

    /**
     * @inheritDoc
     */
    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $serviceExtensions, DbalConfiguration::createWithDefaults());

        $connectionReferences = [$dbalConfiguration->getDeadLetterConnectionReference()];
        foreach (ExtensionObjectResolver::resolve(CustomDeadLetterGateway::class, $serviceExtensions) as $customDeadLetterGateway) {
            $connectionReferences[] = $customDeadLetterGateway->getConnectionReferenceName();
        }

        $extensions = array_map(
            fn (string $connectionReference): DbalTableManagerReference => new DbalTableManagerReference(DeadLetterTableManager::class, $connectionReference),
            array_values(array_unique($connectionReferences)),
        );
        $extensions = [...$extensions, ...DbalDeadLetterPulseFeatures::reportedFor($serviceExtensions, $dbalConfiguration)];
        if ($dbalConfiguration->deadLetterEnabled) {
            $extensions[] = new McpToolRegistration(McpDeadLettersTool::TOOL_REFERENCE);
        }
        if (ExtensionObjectResolver::resolve(PulseConfiguration::class, $serviceExtensions) !== []) {
            $extensions[] = new PulseSnapshotSectionRegistration(sectionName: 'deadLetter', serviceReference: PulseDeadLetterStatus::class, tenantScoped: false);
            if ($dbalConfiguration->deadLetterEnabled) {
                $extensions[] = new PulseSnapshotSectionRegistration(sectionName: 'deadLetters', serviceReference: PulseDeadLetters::class, tenantScoped: true);
            }
        }

        return $extensions;
    }

    /**
     * @param object[] $extensionObjects
     */
    private static function tenancyOf(array $extensionObjects, string $connectionReference): ?MultiTenantConfiguration
    {
        foreach (ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects) as $multiTenantConfiguration) {
            if ($multiTenantConfiguration->getReferenceName() === $connectionReference) {
                return $multiTenantConfiguration;
            }
        }

        return null;
    }

    private function registerPulseActions(Configuration $configuration, InterfaceToCallRegistry $interfaceToCallRegistry, bool $isDeadLetterEnabled, string $serviceName): void
    {
        $sourceService = HeaderBuilder::createOptional('sourceService', DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME);
        $snapshot = ReferenceBuilder::create('snapshot', PulseSnapshot::class);

        if (! $isDeadLetterEnabled) {
            $configuration->registerServiceDefinition(PulseDeadLettersNotConfigured::class, new Definition(PulseDeadLettersNotConfigured::class, [$serviceName]));
            foreach ([self::PULSE_REPLAY_CHANNEL, self::PULSE_DELETE_CHANNEL] as $channel) {
                $configuration->registerMessageHandler(
                    MessageProcessorActivatorBuilder::createForMethod(PulseDeadLettersNotConfigured::class, $interfaceToCallRegistry->getFor(PulseDeadLettersNotConfigured::class, 'refuse'))
                        ->withInputChannelName($channel)
                        ->withMethodParameterConverters([$sourceService, $snapshot])
                );
            }

            return;
        }

        $configuration->registerMessageHandler(
            MessageProcessorActivatorBuilder::createForMethod(PulseDeadLetterActions::class, $interfaceToCallRegistry->getFor(PulseDeadLetterActions::class, 'replay'))
                ->withInputChannelName(self::PULSE_REPLAY_CHANNEL)
                ->withMethodParameterConverters([PulseRequestBodyBuilder::create('payload'), $sourceService, AllHeadersBuilder::createWith('headers'), $snapshot, ReferenceBuilder::create('messagingEntrypoint', MessagingEntrypointService::class)])
        );
        $configuration->registerMessageHandler(
            MessageProcessorActivatorBuilder::createForMethod(PulseDeadLetterActions::class, $interfaceToCallRegistry->getFor(PulseDeadLetterActions::class, 'delete'))
                ->withInputChannelName(self::PULSE_DELETE_CHANNEL)
                ->withMethodParameterConverters([PulseRequestBodyBuilder::create('payload'), $sourceService, AllHeadersBuilder::createWith('headers'), $snapshot])
        );
    }

    private function registerOneTimeCommand(string $methodName, string $commandName, Configuration $configuration, InterfaceToCallRegistry $interfaceToCallRegistry, string $description = ''): void
    {
        [$messageHandlerBuilder, $oneTimeCommandConfiguration] = ConsoleCommandModule::prepareConsoleCommandForReference(
            new Reference(DbalDeadLetterConsoleCommand::class),
            new InterfaceToCallReference(DbalDeadLetterConsoleCommand::class, $methodName),
            $commandName,
            $interfaceToCallRegistry,
            $description
        );
        $configuration
            ->registerMessageHandler($messageHandlerBuilder)
            ->registerConsoleCommand($oneTimeCommandConfiguration);
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }

    private function registerGateway(string $referenceName, string $connectionFactoryReference, string $storeChannelName, bool $isInMemory, Configuration $configuration, bool $holdsPartitions): void
    {
        $storeReference = DbalDeadLetterBuilder::storeReferenceFor($referenceName);
        $deadLetterStore = $isInMemory
            ? new Definition(InMemoryDeadLetterStore::class, [
                DefaultHeaderMapper::createAllHeadersMapping(),
                Reference::to(ConversionService::REFERENCE_NAME),
                Reference::to(MessageBuilder::class),
            ])
            : new Definition(DbalDeadLetterStore::class, [
                CachedConnectionFactory::registerIn($configuration, $connectionFactoryReference, DbalReconnectableConnectionFactory::definitionFor($connectionFactoryReference)),
                DefaultHeaderMapper::createAllHeadersMapping(),
                Reference::to(ConversionService::REFERENCE_NAME),
                Reference::to(RetryRunner::class),
                Reference::to(DeadLetterTableManager::class),
                Reference::to(MessageBuilder::class),
            ]);
        $configuration->registerServiceDefinition(
            $storeReference,
            $holdsPartitions ? PartitionDeadLetterRegistration::dividing(deadLetterStore: $deadLetterStore, storeReference: $storeReference, connectionFactoryReference: $connectionFactoryReference, isInMemory: $isInMemory, configuration: $configuration) : $deadLetterStore
        );

        $configuration
            ->registerMessageHandler(DbalDeadLetterBuilder::createStore($referenceName, $storeChannelName))
            ->registerMessageHandler(DbalDeadLetterBuilder::createDelete($referenceName))
            ->registerMessageHandler(DbalDeadLetterBuilder::createDeleteAll($referenceName))
            ->registerMessageHandler(DbalDeadLetterBuilder::createShow($referenceName))
            ->registerMessageHandler(DbalDeadLetterBuilder::createList($referenceName))
            ->registerMessageHandler(DbalDeadLetterBuilder::createCount($referenceName))
            ->registerMessageHandler(DbalDeadLetterBuilder::createReplay($referenceName))
            ->registerMessageHandler(DbalDeadLetterBuilder::createReplayAll($referenceName))
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create(
                    $referenceName,
                    DeadLetterGateway::class,
                    'store',
                    $storeChannelName
                )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create(
                    $referenceName,
                    DeadLetterGateway::class,
                    'list',
                    DbalDeadLetterBuilder::getChannelName($referenceName, DbalDeadLetterBuilder::LIST_CHANNEL)
                )
                    ->withParameterConverters([
                        GatewayHeaderBuilder::create('limit', DbalDeadLetterBuilder::LIMIT_HEADER),
                        GatewayHeaderBuilder::create('offset', DbalDeadLetterBuilder::OFFSET_HEADER),
                    ])
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create(
                    $referenceName,
                    DeadLetterGateway::class,
                    'show',
                    DbalDeadLetterBuilder::getChannelName($referenceName, DbalDeadLetterBuilder::SHOW_CHANNEL)
                )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create(
                    $referenceName,
                    DeadLetterGateway::class,
                    'count',
                    DbalDeadLetterBuilder::getChannelName($referenceName, DbalDeadLetterBuilder::COUNT_CHANNEL)
                )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create(
                    $referenceName,
                    DeadLetterGateway::class,
                    'replay',
                    DbalDeadLetterBuilder::getChannelName($referenceName, DbalDeadLetterBuilder::REPLAY_CHANNEL)
                )
                    ->withParameterConverters([
                        GatewayHeaderBuilder::create('targetChannel', DbalDeadLetterBuilder::TARGET_CHANNEL_HEADER),
                        GatewayHeaderBuilder::create('ignorePartitionOrder', DbalDeadLetterBuilder::IGNORE_PARTITION_ORDER_HEADER),
                    ])
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create(
                    $referenceName,
                    DeadLetterGateway::class,
                    'replayAll',
                    DbalDeadLetterBuilder::getChannelName($referenceName, DbalDeadLetterBuilder::REPLAY_ALL_CHANNEL)
                )
                    ->withParameterConverters([
                        GatewayHeaderBuilder::create('targetChannel', DbalDeadLetterBuilder::TARGET_CHANNEL_HEADER),
                    ])
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create(
                    $referenceName,
                    DeadLetterGateway::class,
                    'delete',
                    DbalDeadLetterBuilder::getChannelName($referenceName, DbalDeadLetterBuilder::DELETE_CHANNEL)
                )
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create(
                    $referenceName,
                    DeadLetterGateway::class,
                    'deleteAll',
                    DbalDeadLetterBuilder::getChannelName($referenceName, DbalDeadLetterBuilder::DELETE_ALL_CHANNEL)
                )
            );
    }
}
