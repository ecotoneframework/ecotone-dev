<?php

declare(strict_types=1);

namespace Ecotone\SymfonyBundle\Config;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Dbal\DbalConnection;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Symfony\SymfonyConnectionReference;
use Ecotone\Dbal\Connection\ConnectionUsedByEcotone;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Interop\Queue\ConnectionFactory;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class SymfonyConnectionModule extends NoExternalConfigurationModule implements AnnotationModule
{
    public const DOCTRINE_DBAL_CONNECTION_PREFIX = 'ecotone.doctrine.dbal.connection_';

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self();
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $laravelRelatedMultiTenantConfigurations = [];
        $symfonyConnections = ExtensionObjectResolver::resolve(SymfonyConnectionReference::class, $extensionObjects);
        foreach ($symfonyConnections as $connection) {
            SymfonyConnectionDbalGuard::assertDbalInstalledFor(
                $connection->isManagerRegistryBasedConnection()
                    ? "SymfonyConnectionReference::createForManagerRegistry('{$connection->connectionName}')"
                    : "SymfonyConnectionReference::createForConnection('{$connection->connectionName}')"
            );
            ConnectionUsedByEcotone::declareIn($messagingConfiguration, $connection->getReferenceName());
        }
        $multiTenantConfigurations = ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects);

        foreach ($multiTenantConfigurations as $multiTenantConfiguration) {
            foreach ($multiTenantConfiguration->tenantToConnectionMapping as $connectionReference) {
                if ($connectionReference instanceof SymfonyConnectionReference) {
                    $symfonyConnections[] = $connectionReference;
                    $laravelRelatedMultiTenantConfigurations[$multiTenantConfiguration->getReferenceName()] = $multiTenantConfiguration;
                }
            }
        }

        $symfonyConnections = array_unique($symfonyConnections);
        foreach ($symfonyConnections as $connection) {
            if ($connection->isManagerRegistryBasedConnection()) {
                $messagingConfiguration->registerServiceDefinition(
                    $connection->getReferenceName(),
                    new Definition(
                        ConnectionFactory::class,
                        [
                            Reference::to($connection->getManagerRegistryReference()),
                            $connection->connectionName,
                        ],
                        [
                            DbalConnection::class,
                            'createForManagerRegistry',
                        ]
                    )
                );
            } else {
                $referenceToConnection = self::DOCTRINE_DBAL_CONNECTION_PREFIX . $connection->getReferenceName();
                $messagingConfiguration->registerServiceDefinition(
                    $referenceToConnection,
                    new Definition(
                        ConnectionFactory::class,
                        [
                            $connection->connectionName,
                        ],
                        [
                            'doctrine',
                            'getConnection',
                        ]
                    )
                );

                $messagingConfiguration->registerServiceDefinition(
                    $connection->getReferenceName(),
                    new Definition(
                        ConnectionFactory::class,
                        [
                            Reference::to($referenceToConnection),
                            $connection->connectionPoolSize,
                            $connection->connectionPoolWaitSeconds,
                        ],
                        [
                            DbalConnection::class,
                            'createWithCopiesForConcurrentExecutions',
                        ]
                    )
                );
            }
        }
    }

    public function canHandle($extensionObject): bool
    {
        return $extensionObject instanceof SymfonyConnectionReference || $extensionObject instanceof MultiTenantConfiguration;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::SYMFONY_PACKAGE;
    }
}
