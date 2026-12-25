<?php

namespace Ecotone\Amqp\Transaction;

use function array_combine;
use function array_map;

use Ecotone\Amqp\AmqpReconnectableConnectionFactory;
use Ecotone\Amqp\Configuration\AmqpConnectionsInUse;
use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Amqp\AmqpConfiguration;
use Ecotone\Api\Amqp\AmqpConnectionReference;
use Ecotone\Api\Amqp\AmqpTransaction;
use Ecotone\Api\Amqp\ErrorCode\AmqpErrorCode;
use Ecotone\Api\Attribute\AsynchronousRunningEndpoint;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\CommandBus;
use Ecotone\Api\Interceptor\Precedence;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\AroundInterceptorBuilder;
use Ecotone\Messaging\Handler\Recoverability\RetryRunner;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class AmqpTransactionModule implements AnnotationModule
{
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
        $pointcut = AmqpTransaction::class;
        $amqpConfiguration = ExtensionObjectResolver::resolveUnique(AmqpConfiguration::class, $extensionObjects, AmqpConfiguration::createWithDefaults());
        $connectionFactories = $amqpConfiguration->defaultConnectionReferenceNames ?: [AmqpConnectionReference::DEFAULT];
        $amqpTransactions = $this->amqpTransactionsByPlacement();
        $this->refuseAmqpTransactionOnUnconfiguredConnection($amqpTransactions, $connectionFactories);
        $this->requireRegisteredConnections(
            messagingConfiguration: $messagingConfiguration,
            connectionsInUse: AmqpConnectionsInUse::of($extensionObjects, $this->annotationFinder),
            transactionConnectionReferenceNames: $connectionFactories,
            isAnyTransactionOpened: $amqpTransactions !== [] || $amqpConfiguration->transactionOnAsynchronousEndpoints || $amqpConfiguration->transactionOnCommandBus || $amqpConfiguration->transactionOnConsoleCommands,
        );

        if ($amqpConfiguration->transactionOnAsynchronousEndpoints) {
            $pointcut .= '||' . AsynchronousRunningEndpoint::class;
        }
        if ($amqpConfiguration->transactionOnCommandBus) {
            $pointcut .= '||' . CommandBus::class;
        }
        if ($amqpConfiguration->transactionOnConsoleCommands) {
            $pointcut .= '||' . ConsoleCommand::class;
        }

        $messagingConfiguration->registerServiceDefinition(AmqpTransactionInterceptor::class, [
            array_combine($connectionFactories, array_map(
                fn (string $connectionFactory) => CachedConnectionFactory::registerIn(
                    $messagingConfiguration,
                    AmqpReconnectableConnectionFactory::connectionKeyFor($connectionFactory, false),
                    AmqpReconnectableConnectionFactory::definitionFor($connectionFactory, false),
                ),
                $connectionFactories,
            )),
            Reference::to(LoggingGateway::class),
            Reference::to(RetryRunner::class),
        ]);

        $messagingConfiguration
            ->registerAroundMethodInterceptor(
                AroundInterceptorBuilder::create(
                    AmqpTransactionInterceptor::class,
                    $interfaceToCallRegistry->getFor(AmqpTransactionInterceptor::class, 'transactional'),
                    Precedence::DATABASE_TRANSACTION_PRECEDENCE - 1,
                    $pointcut
                )
            );
    }

    /**
     * @return array<string, AmqpTransaction>
     */
    private function amqpTransactionsByPlacement(): array
    {
        $placements = [];
        foreach ($this->annotationFinder->findAnnotatedMethods(AmqpTransaction::class) as $annotatedMethod) {
            $placements[$annotatedMethod->getClassName() . '::' . $annotatedMethod->getMethodName() . '()'] = $annotatedMethod->getAnnotationForMethod();
        }
        foreach ($this->annotationFinder->findAnnotatedClasses(AmqpTransaction::class) as $className) {
            $placements[$className] = $this->annotationFinder->getAttributeForClass($className, AmqpTransaction::class);
        }

        return $placements;
    }

    /**
     * @param array<string, AmqpTransaction> $amqpTransactions
     * @param string[] $configuredConnectionReferenceNames
     */
    private function refuseAmqpTransactionOnUnconfiguredConnection(array $amqpTransactions, array $configuredConnectionReferenceNames): void
    {
        foreach ($amqpTransactions as $placement => $amqpTransaction) {
            foreach ($amqpTransaction->connectionReferenceNames as $connectionReferenceName) {
                if (in_array($connectionReferenceName, $configuredConnectionReferenceNames, true)) {
                    continue;
                }

                throw ConfigurationException::create(
                    "#[AmqpTransaction] on {$placement} names the connection \"{$connectionReferenceName}\", "
                    . 'but Ecotone opens RabbitMQ transactions only on the connections in AmqpConfiguration::withDefaultConnectionReferenceNames(): "'
                    . implode('", "', $configuredConnectionReferenceNames) . "\". Either add \"{$connectionReferenceName}\" to AmqpConfiguration::createWithDefaults()->withDefaultConnectionReferenceNames([...]) "
                    . 'in a #[ServiceContext] method, or name one of the configured connections in #[AmqpTransaction([...])].',
                    AmqpErrorCode::TransactionOnUnconfiguredConnection
                );
            }
        }
    }

    /**
     * @param string[] $transactionConnectionReferenceNames
     */
    private function requireRegisteredConnections(Configuration $messagingConfiguration, AmqpConnectionsInUse $connectionsInUse, array $transactionConnectionReferenceNames, bool $isAnyTransactionOpened): void
    {
        $referenceNames = $connectionsInUse->referenceNames();
        if ($connectionsInUse->isAnythingPublished() || $isAnyTransactionOpened) {
            $referenceNames = [...$referenceNames, ...$transactionConnectionReferenceNames];
        }

        foreach (array_unique($referenceNames) as $referenceName) {
            $messagingConfiguration->requireReference($referenceName, AmqpReconnectableConnectionFactory::refusalOfUnregisteredConnection($referenceName));
        }
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        return AmqpTransactionPulseFeatures::reportedFor($serviceExtensions);
    }

    /**
     * @inheritDoc
     */
    public function getModulePackageName(): string
    {
        return ModulePackageList::AMQP_PACKAGE;
    }
}
