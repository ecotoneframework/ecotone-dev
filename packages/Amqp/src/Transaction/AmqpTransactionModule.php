<?php

namespace Ecotone\Amqp\Transaction;

use function array_combine;
use function array_map;

use Ecotone\Amqp\AmqpReconnectableConnectionFactory;
use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Amqp\AmqpConfiguration;
use Ecotone\Api\Amqp\AmqpConnectionReference;
use Ecotone\Api\Amqp\AmqpTransaction;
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
    private function __construct()
    {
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
    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $connectionFactories = [AmqpConnectionReference::DEFAULT];
        $pointcut = AmqpTransaction::class;
        $amqpConfiguration = ExtensionObjectResolver::resolveUnique(AmqpConfiguration::class, $extensionObjects, AmqpConfiguration::createWithDefaults());
        ;

        if ($amqpConfiguration->transactionOnAsynchronousEndpoints) {
            $pointcut .= '||' . AsynchronousRunningEndpoint::class;
        }
        if ($amqpConfiguration->transactionOnCommandBus) {
            $pointcut .= '||' . CommandBus::class;
        }
        if ($amqpConfiguration->transactionOnConsoleCommands) {
            $pointcut .= '||' . ConsoleCommand::class;
        }
        if ($amqpConfiguration->defaultConnectionReferenceNames) {
            $connectionFactories = $amqpConfiguration->defaultConnectionReferenceNames;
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
