<?php

namespace Ecotone\Dbal\Deduplication;

use Ecotone\AnnotationFinder\AnnotatedFinding;
use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\Asynchronous;
use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\Deduplicated;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Attribute\WithoutDeduplication;
use Ecotone\Api\Dbal\ErrorCode\RecoverabilityErrorCode;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Interceptor\Precedence;
use Ecotone\Dbal\Configuration\StorageKeptInMemory;
use Ecotone\Dbal\Database\DbalTableManagerReference;
use Ecotone\Dbal\Database\DeduplicationTableManager;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Messaging\Attribute\IdentifiedAnnotation;
use Ecotone\Messaging\Attribute\MessageConsumer;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\ConsoleCommandConfiguration;
use Ecotone\Messaging\Config\ConsoleInvocationResolver;
use Ecotone\Messaging\Config\Container\AttributeDefinition;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Endpoint\InboundChannelAdapter\InboundChannelAdapterBuilder;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptorBuilder;
use Ecotone\Messaging\Handler\ServiceActivator\MessageProcessorActivatorBuilder;
use Ecotone\Messaging\NullableMessageChannel;
use Ecotone\Messaging\Support\LicensingException;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class DeduplicationModule implements AnnotationModule
{
    public const REMOVE_MESSAGE_AFTER_7_DAYS = 1000 * 60 * 60 * 24 * 7;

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
        $this->verifyEnterpriseFeatures($messagingConfiguration);

        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $extensionObjects, DbalConfiguration::createWithDefaults());
        $serviceConfiguration = ExtensionObjectResolver::resolveUnique(ServiceConfiguration::class, $extensionObjects, ServiceConfiguration::createWithDefaults());

        $isDeduplicatedEnabled = $dbalConfiguration->deduplicatedEnabled;
        $hasDeduplicatedHandlers = ! empty($this->annotationFinder->findAnnotatedMethods(Deduplicated::class));
        $this->switchDeduplicationOffWhereAsked($messagingConfiguration);
        $connectionFactory     = $dbalConfiguration->getDeduplicationConnectionReference();

        $pointcut = Deduplicated::class;
        if ($isDeduplicatedEnabled) {
            $pointcut .= '||' . AsynchronousRunningEndpoint::class;
        }

        $consoleInvocationPrefix = ConsoleInvocationResolver::resolveConsolePrefix(ExtensionObjectResolver::resolveUnique(BootstrapConfiguration::class, $extensionObjects, BootstrapConfiguration::createWithDefaults()));

        $messagingConfiguration->registerServiceDefinition(
            DeduplicationTableManager::class,
            new Definition(DeduplicationTableManager::class, [
                DbalHandledMessages::DEFAULT_DEDUPLICATION_TABLE,
                ($isDeduplicatedEnabled || $hasDeduplicatedHandlers) && ! StorageKeptInMemory::resolvedFrom($extensionObjects)->deduplication,
                $consoleInvocationPrefix,
                $connectionFactory,
            ])
        );

        $messagingConfiguration->registerServiceDefinition(
            HandledMessages::class,
            StorageKeptInMemory::resolvedFrom($extensionObjects)->deduplication
                ? new Definition(InMemoryHandledMessages::class)
                : new Definition(DbalHandledMessages::class, [
                    CachedConnectionFactory::registerIn($messagingConfiguration, $connectionFactory, DbalReconnectableConnectionFactory::definitionFor($connectionFactory)),
                    $dbalConfiguration->deduplicationRemovalBatchSize,
                    new Reference(DeduplicationTableManager::class),
                ])
        );

        $messagingConfiguration->registerServiceDefinition(
            DeduplicationInterceptor::class,
            new Definition(
                DeduplicationInterceptor::class,
                [
                    new Reference(HandledMessages::class),
                    new Reference(EcotoneClockInterface::class),
                    $dbalConfiguration->minimumTimeToRemoveMessageInMilliseconds,
                    new Reference(LoggingGateway::class),
                ]
            )
        );

        $messagingConfiguration
            ->registerAroundMethodInterceptor(
                AroundInterceptorBuilder::create(
                    DeduplicationInterceptor::class,
                    $interfaceToCallRegistry->getFor(DeduplicationInterceptor::class, 'deduplicate'),
                    Precedence::DATABASE_TRANSACTION_PRECEDENCE + 100,
                    $pointcut
                )
            )
            ->registerMessageHandler(
                MessageProcessorActivatorBuilder::createForMethod(
                    DeduplicationInterceptor::class,
                    'removeExpiredMessages'
                )->withInputChannelName($inputChannelName = 'ecotone.deduplication.removeExpiredMessages')
                    ->withEndpointAnnotations([new AttributeDefinition(WithoutDatabaseTransaction::class)])
            )
            ->registerConsoleCommand(ConsoleCommandConfiguration::create(
                $inputChannelName,
                'ecotone:deduplication:remove-expired-messages',
                [],
                'Removes expired message deduplication entries'
            ));

        if ($isDeduplicatedEnabled) {
            $messagingConfiguration->registerConsumer(
                InboundChannelAdapterBuilder::create(
                    NullableMessageChannel::CHANNEL_NAME,
                    DeduplicationInterceptor::class,
                    $interfaceToCallRegistry->getFor(DeduplicationInterceptor::class, 'removeExpiredMessages'),
                )
                    ->withEndpointId('ecotone.deduplication.cleanup')
                    ->withEndpointAnnotations([new AttributeDefinition(WithoutDatabaseTransaction::class), new AttributeDefinition(WithoutDeduplication::class)]),
            );
        }
    }

    /**
     * @inheritDoc
     */
    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $serviceExtensions, DbalConfiguration::createWithDefaults());

        $extensions = [
            new DbalTableManagerReference(DeduplicationTableManager::class, $dbalConfiguration->getDeduplicationConnectionReference()),
        ];

        return [...$extensions, ...DeduplicationPulseFeatures::reportedFor(serviceExtensions: $serviceExtensions, dbalConfiguration: $dbalConfiguration, annotationFinder: $this->annotationFinder), ...DeduplicationPulseFeatures::consumerFeaturesFor(serviceExtensions: $serviceExtensions, dbalConfiguration: $dbalConfiguration, annotationFinder: $this->annotationFinder)];
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }

    private function switchDeduplicationOffWhereAsked(Configuration $messagingConfiguration): void
    {
        foreach ($this->annotationFinder->findAnnotatedMethods(Deduplicated::class) as $deduplicatedHandler) {
            if ($deduplicatedHandler->hasMethodAnnotation(WithoutDeduplication::class) || $deduplicatedHandler->hasClassAnnotation(WithoutDeduplication::class)) {
                throw ConfigurationException::create(sprintf(
                    '%s::%s has both #[Deduplicated] and #[WithoutDeduplication], which contradict each other. Keep #[Deduplicated] to skip a message the handler already handled, or keep #[WithoutDeduplication] to handle every message that arrives.',
                    $deduplicatedHandler->getClassName(),
                    $deduplicatedHandler->getMethodName(),
                ), RecoverabilityErrorCode::DeduplicatedWithWithoutDeduplication);
            }
        }

        foreach ($this->annotationFinder->findAnnotatedMethods(WithoutDeduplication::class) as $method) {
            $handlers = self::annotationsOf($method, IdentifiedAnnotation::class);
            if ($handlers === []) {
                throw ConfigurationException::create(sprintf(
                    '%s::%s has #[WithoutDeduplication], but it handles no message. Put #[WithoutDeduplication] on an #[Asynchronous] message handler or on its class, or remove it.',
                    $method->getClassName(),
                    $method->getMethodName(),
                ), RecoverabilityErrorCode::WithoutDeduplicationOnNoHandler);
            }
            if (self::annotationsOf($method, MessageConsumer::class) !== []) {
                continue;
            }
            if (! $method->hasMethodAnnotation(Asynchronous::class) && ! $method->hasClassAnnotation(Asynchronous::class)) {
                throw ConfigurationException::create(sprintf(
                    '%s::%s has #[WithoutDeduplication], but it is not handled asynchronously, and only a message consumed from a message channel is deduplicated. Add #[Asynchronous] to the handler, or remove #[WithoutDeduplication].',
                    $method->getClassName(),
                    $method->getMethodName(),
                ), RecoverabilityErrorCode::WithoutDeduplicationOnSynchronousHandler);
            }
            foreach ($handlers as $handler) {
                $messagingConfiguration->registerAsynchronousExecutionAttribute($handler->getEndpointId(), new WithoutDeduplication());
            }
        }

        $asynchronousHandlersOfClass = [];
        foreach ($this->annotationFinder->findCombined(WithoutDeduplication::class, IdentifiedAnnotation::class) as $method) {
            $asynchronousHandlersOfClass[$method->getClassName()] ??= 0;
            if (self::annotationsOf($method, MessageConsumer::class) !== []) {
                $asynchronousHandlersOfClass[$method->getClassName()]++;
                continue;
            }
            if (! $method->hasMethodAnnotation(Asynchronous::class) && ! $method->hasClassAnnotation(Asynchronous::class)) {
                continue;
            }
            $asynchronousHandlersOfClass[$method->getClassName()]++;
            if ($method->hasMethodAnnotation(WithoutDeduplication::class)) {
                continue;
            }
            $messagingConfiguration->registerAsynchronousExecutionAttribute($method->getAnnotationForMethod()->getEndpointId(), new WithoutDeduplication());
        }
        foreach ($asynchronousHandlersOfClass as $className => $asynchronousHandlers) {
            if ($asynchronousHandlers === 0) {
                throw ConfigurationException::create(sprintf(
                    '%s has #[WithoutDeduplication], but none of its handlers is handled asynchronously, and only a message consumed from a message channel is deduplicated. Add #[Asynchronous] to the class or to its handlers, or remove #[WithoutDeduplication].',
                    $className,
                ), RecoverabilityErrorCode::WithoutDeduplicationOnClassWithoutAsynchronousHandler);
            }
        }
    }

    /**
     * @template T of object
     * @param class-string<T> $type
     * @return list<T>
     */
    private static function annotationsOf(AnnotatedFinding $method, string $type): array
    {
        return array_values(array_filter($method->getMethodAnnotations(), static fn (object $annotation): bool => $annotation instanceof $type));
    }

    private function verifyEnterpriseFeatures(Configuration $messagingConfiguration): void
    {
        if ($messagingConfiguration->isRunningForEnterpriseLicence()) {
            return;
        }

        // Check for Deduplicated attribute on interfaces/gateways (class-level usage)
        $deduplicatedClasses = $this->annotationFinder->findAnnotatedClasses(Deduplicated::class);

        if (! empty($deduplicatedClasses)) {
            $classNames = implode(', ', $deduplicatedClasses);
            throw LicensingException::create("Deduplicated attribute on interfaces/gateways ({$classNames}) is available only with Ecotone Enterprise licence. This functionality requires enterprise mode to ensure proper gateway-level deduplication. See https://docs.ecotone.tech/enterprise for details.", LicenceErrorCode::DeduplicatedGateway);
        }
    }
}
