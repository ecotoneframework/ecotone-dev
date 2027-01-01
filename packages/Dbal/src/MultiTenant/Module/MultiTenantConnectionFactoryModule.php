<?php

declare(strict_types=1);

namespace Ecotone\Dbal\MultiTenant\Module;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\MessageGateway;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Attribute\PropagateHeaders;
use Ecotone\Api\Dbal\Attribute\OnTenantActivation;
use Ecotone\Api\Dbal\Attribute\OnTenantDeactivation;
use Ecotone\Api\Dbal\Attribute\WithTenantResolver;
use Ecotone\Api\Dbal\ErrorCode\DatabaseErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\Dbal\MultiTenantConnectionFactory;
use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Api\ExtensionObject\DistributedServiceMap;
use Ecotone\Api\ExtensionObject\DynamicMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\ExtensionObject\SimpleMessageChannelBuilder;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Gateway\DistributedBus;
use Ecotone\Api\Gateway\EventBus;
use Ecotone\Api\Gateway\QueryBus;
use Ecotone\Api\Interceptor\Precedence;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Dbal\DbalInboundChannelAdapterBuilder;
use Ecotone\Dbal\MultiTenant\BatchOfOneTenant;
use Ecotone\Dbal\MultiTenant\DatabaseOfSendingTenant;
use Ecotone\Dbal\MultiTenant\HeaderBasedMultiTenantConnectionFactory;
use Ecotone\Dbal\MultiTenant\MultiTenantHeaderResolver;
use Ecotone\Dbal\MultiTenant\NamedTenantIsGiven;
use Ecotone\Dbal\MultiTenant\RoundRobinOfTenants;
use Ecotone\Dbal\MultiTenant\TargetTenantOfReceivedMessage;
use Ecotone\Dbal\MultiTenant\TenantOfSendingService;
use Ecotone\Messaging\Attribute\ChannelAdapter;
use Ecotone\Messaging\Attribute\MessageConsumer;
use Ecotone\Messaging\Channel\Collector\BatchesOfCollectedMessages;
use Ecotone\Messaging\Channel\SimpleChannelInterceptorBuilder;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\DataProtection\ProtectedValues;
use Ecotone\Messaging\Endpoint\PollingConsumer\HeadersOfReceivedMessage;
use Ecotone\Messaging\Endpoint\PollingConsumer\PollTurn;
use Ecotone\Messaging\Gateway\MessagingEntrypointService;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptorBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\MethodInterceptorBuilder;
use Ecotone\Messaging\PrecedenceChannelInterceptor;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Modelling\MessageHandling\Distribution\DistributionEntrypoint;
use Ecotone\Modelling\MessageHandling\Distribution\HeadersKeptInThisServiceChannelInterceptor;
use Ecotone\Modelling\MessageHandling\Distribution\HeadersOfTheSenderDropped;
use Ecotone\Modelling\MessageHandling\Distribution\Module\DistributedBusWithServiceMapModule;
use Ecotone\Modelling\MessageHandling\MetadataPropagator\MessageHeadersPropagatorInterceptor;
use Psr\Container\ContainerInterface;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class MultiTenantConnectionFactoryModule extends NoExternalConfigurationModule implements AnnotationModule
{
    private const KEPT_ON_CHANNELS_TO_OTHER_SERVICES = HeadersKeptInThisServiceChannelInterceptor::class . '.channels_to_other_services';
    private const KEPT_ON_CHANNELS_OF_THIS_SERVICE = HeadersKeptInThisServiceChannelInterceptor::class . '.channels_of_this_service';

    /**
     * @param array<int, string> $tenantResolverPlacements
     * @param array<int, string> $invalidTenantResolverPlacements
     * @param array<int, string> $multiTenantAttributePlacements
     */
    private function __construct(
        private array $tenantResolverPlacements,
        private array $invalidTenantResolverPlacements,
        private array $multiTenantAttributePlacements,
    ) {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        $allPlacements = [];
        $invalid = [];
        $multiTenantAttributePlacements = [];
        foreach ($annotationRegistrationService->findAnnotatedMethods(WithTenantResolver::class) as $annotatedMethod) {
            $location = $annotatedMethod->getClassName() . '::' . $annotatedMethod->getMethodName();
            $allPlacements[] = $location;

            $isOnInboundAdapter = false;
            foreach ($annotatedMethod->getMethodAnnotations() as $annotation) {
                if ($annotation instanceof ChannelAdapter || $annotation instanceof MessageConsumer) {
                    $isOnInboundAdapter = true;
                    break;
                }
            }
            if (! $isOnInboundAdapter) {
                $invalid[] = $location;
            }
        }

        foreach ([OnTenantActivation::class, OnTenantDeactivation::class] as $attributeClassName) {
            foreach ($annotationRegistrationService->findAnnotatedMethods($attributeClassName) as $annotatedMethod) {
                $multiTenantAttributePlacements[] = $attributeClassName . ' on ' . $annotatedMethod->getClassName() . '::' . $annotatedMethod->getMethodName();
            }
        }

        return new self($allPlacements, $invalid, array_values(array_unique($multiTenantAttributePlacements)));
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        if ($this->invalidTenantResolverPlacements !== []) {
            $placements = implode(', ', $this->invalidTenantResolverPlacements);
            throw ConfigurationException::create(
                "#[WithTenantResolver] on {$placements} is invalid: it may only be placed on an inbound channel adapter method — #[KafkaConsumer], #[RabbitConsumer] or #[Scheduled] — where messages arrive from outside the application without a tenant header. "
                . 'Internal Message Channels — including those used by synchronous and asynchronous #[CommandHandler] / #[EventHandler] / #[QueryHandler] / #[InternalHandler] handlers — already carry the tenant context propagated from the originating bus call, so there is no header to derive there. '
                . "Remove #[WithTenantResolver] from {$placements}; if the handler processes messages that arrive from outside the application, place it on the #[KafkaConsumer], #[RabbitConsumer] or #[Scheduled] method that receives them instead.",
                DatabaseErrorCode::TenantResolverMisplaced
            );
        }

        if ($this->tenantResolverPlacements !== [] && ! $messagingConfiguration->isRunningForEnterpriseLicence()) {
            throw LicensingException::create(sprintf(
                'WithTenantResolver attribute on %s requires Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise.',
                implode(', ', $this->tenantResolverPlacements)
            ), LicenceErrorCode::TenantResolver);
        }

        $multiTenantConfigurations = ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects);
        if (count($multiTenantConfigurations) > 1) {
            throw ConfigurationException::create(sprintf(
                'This application registers %d MultiTenantConfigurations (as `%s`), and Ecotone handles a message on the connection of one active tenant, so only one can be registered. '
                . 'Keep a single MultiTenantConfiguration and map every tenant to its connection in it. '
                . "A database that is not split by tenant is registered as a connection of its own and taken with #[CurrentConnection('its_reference_name')]. "
                . "A tenant maps to one connection: a second database split by tenant is not switched by Ecotone, so choose its connection in your own code from the tenant header, #[Header('tenant')] string \$tenant.",
                count($multiTenantConfigurations),
                implode('`, `', array_map(static fn (MultiTenantConfiguration $configuration): string => $configuration->getReferenceName(), $multiTenantConfigurations)),
            ), DatabaseErrorCode::MultiTenantConfigurationDuplicated);
        }

        if (($multiTenantConfigurations !== [] || $this->multiTenantAttributePlacements !== []) && ! $messagingConfiguration->isRunningForEnterpriseLicence()) {
            throw LicensingException::create(sprintf(
                'Multi-tenancy requires Ecotone Enterprise licence when using MultiTenantConfiguration or multi-tenant attributes (%s). See https://docs.ecotone.tech/enterprise.',
                $this->multiTenantAttributePlacements === [] ? 'configuration present' : implode(', ', $this->multiTenantAttributePlacements)
            ), LicenceErrorCode::MultiTenancy);
        }

        $messagingConfiguration->registerMessageChannel(
            SimpleMessageChannelBuilder::createPublishSubscribeChannel(HeaderBasedMultiTenantConnectionFactory::TENANT_ACTIVATED_CHANNEL_NAME)
        );
        $messagingConfiguration->registerMessageChannel(
            SimpleMessageChannelBuilder::createPublishSubscribeChannel(HeaderBasedMultiTenantConnectionFactory::TENANT_DEACTIVATED_CHANNEL_NAME)
        );

        if ($multiTenantConfigurations !== []) {
            $messagingConfiguration->addCompilerPass(new IncludeTenantHeaderInLogContext(
                array_values(array_unique(array_map(
                    fn (MultiTenantConfiguration $multiTenantConfig): string => $multiTenantConfig->tenantHeaderName,
                    $multiTenantConfigurations
                )))
            ));
        }

        foreach ($multiTenantConfigurations as $multiTenantConfig) {
            $messagingConfiguration->registerServiceDefinition(
                PollTurn::class,
                new Definition(PollTurn::class, [max(1, count($multiTenantConfig->tenantToConnectionMapping))])
            );
            $messagingConfiguration->registerServiceDefinition(
                $multiTenantConfig->getReferenceName(),
                new Definition(
                    HeaderBasedMultiTenantConnectionFactory::class,
                    [
                        $multiTenantConfig->tenantHeaderName,
                        $multiTenantConfig->tenantToConnectionMapping,
                        Reference::to(MessagingEntrypointService::class),
                        Reference::to(MessageHeadersPropagatorInterceptor::class),
                        Reference::to(ContainerInterface::class),
                        Reference::to(LoggingGateway::class),
                        new Definition(
                            RoundRobinOfTenants::class,
                            [
                                array_map(strval(...), array_keys($multiTenantConfig->tenantToConnectionMapping)),
                            ]
                        ),
                        Reference::to(PollTurn::class),
                        Reference::to(ProtectedValues::class),
                        $multiTenantConfig->defaultConnectionName,
                    ]
                )
            );
            $messagingConfiguration->registerServiceDefinition(
                MultiTenantConnectionFactory::class,
                new Reference($multiTenantConfig->getReferenceName())
            );

            $messagingConfiguration->registerServiceDefinition(
                DbalInboundChannelAdapterBuilder::receivedMessageListenerFor($multiTenantConfig->getReferenceName()),
                new Reference($multiTenantConfig->getReferenceName())
            );

            $interfaceToCall = $interfaceToCallRegistry->getFor(HeaderBasedMultiTenantConnectionFactory::class, 'enablePollingConsumerPropagation');
            /** Register interceptors to enable tenant when polling (no metadata context available) */
            $messagingConfiguration->registerBeforeMethodInterceptor(MethodInterceptorBuilder::create(
                Reference::to($multiTenantConfig->getReferenceName()),
                $interfaceToCall,
                0,
                MessageHeadersPropagatorInterceptor::class . '::' . 'enablePollingConsumerPropagation'
            ));

            $interfaceToCall = $interfaceToCallRegistry->getFor(HeaderBasedMultiTenantConnectionFactory::class, 'disablePollingConsumerPropagation');
            $messagingConfiguration->registerBeforeMethodInterceptor(MethodInterceptorBuilder::create(
                Reference::to($multiTenantConfig->getReferenceName()),
                $interfaceToCall,
                0,
                MessageHeadersPropagatorInterceptor::class . '::' . 'disablePollingConsumerPropagation'
            ));

            $messagingConfiguration->registerAroundMethodInterceptor(
                AroundInterceptorBuilder::create(
                    referenceName: $multiTenantConfig->getReferenceName(),
                    interfaceToCall: $interfaceToCallRegistry->getFor(HeaderBasedMultiTenantConnectionFactory::class, 'useTenantOfDistributedSend'),
                    precedence: Precedence::BETWEEN_INSTANT_RETRY_AND_TRANSACTION_PRECEDENCE,
                    pointcut: DistributedBus::class,
                )
            );

            $messagingConfiguration->registerServiceDefinition(
                TenantOfSendingService::class,
                new Definition(TenantOfSendingService::class, [
                    $multiTenantConfig->tenantHeaderName,
                    Reference::to($multiTenantConfig->getReferenceName()),
                    Reference::to(MessageBuilder::class),
                ])
            );
            $messagingConfiguration->registerBeforeMethodInterceptor(
                MethodInterceptorBuilder::create(
                    interceptorReference: Reference::to(TenantOfSendingService::class),
                    interceptorInterface: $interfaceToCallRegistry->getFor(TenantOfSendingService::class, 'nameOnDistributedMessage'),
                    precedence: Precedence::SYSTEM_PRECEDENCE_AFTER,
                    pointcut: DistributedBus::class,
                )
            );
            foreach (ExtensionObjectResolver::resolve(DistributedServiceMap::class, $extensionObjects) as $distributedServiceMap) {
                $messagingConfiguration->registerChannelInterceptor(SimpleChannelInterceptorBuilder::create(
                    channelName: DistributedBusWithServiceMapModule::outboundDistributionChannelFor($distributedServiceMap),
                    referenceName: TenantOfSendingService::class,
                ));
            }
            $this->registerHeadersKeptInThisService(
                messagingConfiguration: $messagingConfiguration,
                extensionObjects: $extensionObjects,
                multiTenantConfiguration: $multiTenantConfig,
            );
            $this->registerBatchOfOneTenant(
                messagingConfiguration: $messagingConfiguration,
                extensionObjects: $extensionObjects,
                multiTenantConfiguration: $multiTenantConfig,
            );

            $messagingConfiguration->registerServiceDefinition(
                TargetTenantOfReceivedMessage::class,
                new Definition(TargetTenantOfReceivedMessage::class, [
                    $multiTenantConfig->tenantHeaderName,
                    Reference::to(HeadersOfTheSenderDropped::class),
                    Reference::to(MessageBuilder::class),
                ])
            );
            $messagingConfiguration->registerServiceDefinition(
                HeadersOfReceivedMessage::class,
                new Reference(TargetTenantOfReceivedMessage::class)
            );
            $messagingConfiguration->registerBeforeMethodInterceptor(
                MethodInterceptorBuilder::create(
                    interceptorReference: Reference::to(TargetTenantOfReceivedMessage::class),
                    interceptorInterface: $interfaceToCallRegistry->getFor(TargetTenantOfReceivedMessage::class, 'asTenantOfThisService'),
                    precedence: Precedence::SYSTEM_PRECEDENCE_BEFORE,
                    pointcut: DistributionEntrypoint::class,
                    changeHeaders: true,
                )
            );

            /** Register interceptor to propagate current active tenant */
            $messagingConfiguration->registerAroundMethodInterceptor(
                AroundInterceptorBuilder::create(
                    $multiTenantConfig->getReferenceName(),
                    $interfaceToCallRegistry->getFor(
                        HeaderBasedMultiTenantConnectionFactory::class,
                        'propagateTenant'
                    ),
                    Precedence::BETWEEN_INSTANT_RETRY_AND_TRANSACTION_PRECEDENCE,
                    CommandBus::class . '||' .
                    QueryBus::class . '||' .
                    EventBus::class . '||' .
                    AsynchronousRunningEndpoint::class  . '||' .
                    PropagateHeaders::class  . '||' .
                    MessageGateway::class . '||' .
                    ConsoleCommand::class
                )
            );

            $resolverReference = 'multi_tenant_header_resolver.' . $multiTenantConfig->getReferenceName();
            $messagingConfiguration->registerServiceDefinition(
                $resolverReference,
                new Definition(
                    MultiTenantHeaderResolver::class,
                    [
                        $multiTenantConfig->tenantHeaderName,
                    ]
                )
            );

            $messagingConfiguration->registerBeforeMethodInterceptor(
                MethodInterceptorBuilder::create(
                    Reference::to($resolverReference),
                    $interfaceToCallRegistry->getFor(MultiTenantHeaderResolver::class, 'resolve'),
                    Precedence::DEFAULT_PRECEDENCE,
                    WithTenantResolver::class,
                    true
                )
            );
        }
    }

    /**
     * @param array<object> $extensionObjects
     */
    private function registerBatchOfOneTenant(Configuration $messagingConfiguration, array $extensionObjects, MultiTenantConfiguration $multiTenantConfiguration): void
    {
        $messagingConfiguration->registerServiceDefinition(
            BatchOfOneTenant::class,
            new Definition(BatchOfOneTenant::class, [$multiTenantConfiguration->tenantHeaderName, Reference::to($multiTenantConfiguration->getReferenceName()), Reference::to(BatchesOfCollectedMessages::class)])
        );

        foreach (ExtensionObjectResolver::resolve(DbalBackedMessageChannelBuilder::class, $extensionObjects) as $channel) {
            if (! $this->storesInDatabasesOfTenants($channel, $multiTenantConfiguration)) {
                continue;
            }

            $messagingConfiguration->registerChannelInterceptor(
                SimpleChannelInterceptorBuilder::create(channelName: $channel->getMessageChannelName(), referenceName: BatchOfOneTenant::class)
                    ->withPrecedence(PrecedenceChannelInterceptor::TRACE_OF_SENDER_PRECEDENCE + 1)
            );
        }
    }

    /**
     * @param array<object> $extensionObjects
     */
    private function registerHeadersKeptInThisService(Configuration $messagingConfiguration, array $extensionObjects, MultiTenantConfiguration $multiTenantConfiguration): void
    {
        $distributedServiceMaps = ExtensionObjectResolver::resolve(DistributedServiceMap::class, $extensionObjects);
        if ($distributedServiceMaps === []) {
            return;
        }
        $channelsToOtherServices = array_merge(...array_map(
            static fn (DistributedServiceMap $serviceMap): array => [...array_values($serviceMap->commandMapping), ...array_map(strval(...), array_keys($serviceMap->eventSubscriptions))],
            $distributedServiceMaps,
        ));

        foreach ([self::KEPT_ON_CHANNELS_TO_OTHER_SERVICES => true, self::KEPT_ON_CHANNELS_OF_THIS_SERVICE => false] as $referenceName => $sendsToAnotherService) {
            $messagingConfiguration->registerServiceDefinition(
                $referenceName,
                new Definition(HeadersKeptInThisServiceChannelInterceptor::class, [$sendsToAnotherService, Reference::to(MessageBuilder::class)])
            );
        }
        $messagingConfiguration->registerServiceDefinition(
            DatabaseOfSendingTenant::class,
            new Definition(DatabaseOfSendingTenant::class, [Reference::to($multiTenantConfiguration->getReferenceName())])
        );
        $messagingConfiguration->registerServiceDefinition(
            NamedTenantIsGiven::class,
            new Definition(NamedTenantIsGiven::class, [$multiTenantConfiguration->tenantHeaderName, Reference::to($multiTenantConfiguration->getReferenceName())])
        );

        foreach (ExtensionObjectResolver::resolve(MessageChannelBuilder::class, $extensionObjects) as $channel) {
            if ($channel instanceof DynamicMessageChannelBuilder && $channel->internalMessageChannels === []) {
                continue;
            }

            $messagingConfiguration->registerChannelInterceptor(
                SimpleChannelInterceptorBuilder::create(
                    channelName: $channel->getMessageChannelName(),
                    referenceName: in_array($channel->getMessageChannelName(), $channelsToOtherServices, true) ? self::KEPT_ON_CHANNELS_TO_OTHER_SERVICES : self::KEPT_ON_CHANNELS_OF_THIS_SERVICE,
                )
                    ->withPrecedence(PrecedenceChannelInterceptor::KEPT_IN_THIS_SERVICE_PRECEDENCE)
            );
            if ($this->storesInDatabasesOfTenants($channel, $multiTenantConfiguration)) {
                $messagingConfiguration->registerChannelInterceptor(
                    SimpleChannelInterceptorBuilder::create(channelName: $channel->getMessageChannelName(), referenceName: NamedTenantIsGiven::class)
                        ->withPrecedence(PrecedenceChannelInterceptor::KEPT_IN_THIS_SERVICE_PRECEDENCE - 1)
                );
            }
            if ($channel->isPollable()) {
                $messagingConfiguration->registerChannelInterceptor(
                    SimpleChannelInterceptorBuilder::create(channelName: $channel->getMessageChannelName(), referenceName: DatabaseOfSendingTenant::class)
                        ->withPrecedence(PrecedenceChannelInterceptor::DATABASE_OF_SEND_PRECEDENCE)
                );
            }
        }
    }

    private function storesInDatabasesOfTenants(MessageChannelBuilder $channel, MultiTenantConfiguration $multiTenantConfiguration): bool
    {
        if ($channel instanceof DynamicMessageChannelBuilder) {
            return array_filter($channel->internalMessageChannels, fn (MessageChannelBuilder $internalChannel): bool => $this->storesInDatabasesOfTenants($internalChannel, $multiTenantConfiguration)) !== [];
        }

        return $channel instanceof DbalBackedMessageChannelBuilder && $channel->connectionReferenceName === $multiTenantConfiguration->getReferenceName();
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        return MultiTenantPulseFeatures::reportedFor($serviceExtensions);
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }
}
