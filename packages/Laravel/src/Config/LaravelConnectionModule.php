<?php

declare(strict_types=1);

namespace Ecotone\Laravel\Config;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\Laravel\LaravelConnectionReference;
use Ecotone\Dbal\Connection\ConnectionUsedByEcotone;
use Ecotone\Dbal\MultiTenant\HeaderBasedMultiTenantConnectionFactory;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\ServiceActivator\MessageProcessorActivatorBuilder;
use Ecotone\Messaging\Support\LicensingException;
use Interop\Queue\ConnectionFactory;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class LaravelConnectionModule extends NoExternalConfigurationModule implements AnnotationModule
{
    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self();
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $laravelConnections = ExtensionObjectResolver::resolve(LaravelConnectionReference::class, $extensionObjects);
        foreach ($laravelConnections as $connection) {
            LaravelConnectionDbalGuard::assertDbalInstalledFor("LaravelConnectionReference::create('{$connection->laravelConnectionName}')");
            ConnectionUsedByEcotone::declareIn($messagingConfiguration, $connection->getReferenceName());
        }

        if (! class_exists(HeaderBasedMultiTenantConnectionFactory::class)) {
            return;
        }

        $laravelRelatedMultiTenantConfigurations = [];
        $multiTenantConfigurations = ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects);

        foreach ($multiTenantConfigurations as $multiTenantConfiguration) {
            foreach ($multiTenantConfiguration->tenantToConnectionMapping as $connectionReference) {
                if ($connectionReference instanceof LaravelConnectionReference) {
                    $laravelConnections[] = $connectionReference;
                    $laravelRelatedMultiTenantConfigurations[$multiTenantConfiguration->getReferenceName()] = $multiTenantConfiguration;
                }
            }
        }

        $laravelConnections = array_unique($laravelConnections);
        foreach ($laravelConnections as $connection) {
            $messagingConfiguration->registerServiceDefinition(
                $connection->getReferenceName(),
                new Definition(
                    ConnectionFactory::class,
                    [
                        $connection,
                    ],
                    [
                        LaravelConnectionResolver::class,
                        'resolveLaravelConnection',
                    ]
                )
            );
        }

        if ($laravelRelatedMultiTenantConfigurations === []) {
            return;
        }

        if (! $messagingConfiguration->isRunningForEnterpriseLicence()) {
            throw LicensingException::create('Laravel multi-tenant database switching requires Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise.', LicenceErrorCode::LaravelMultiTenantSwitching);
        }

        $messagingConfiguration->registerServiceDefinition(
            LaravelTenantDatabaseSwitcher::class,
            new Definition(
                LaravelTenantDatabaseSwitcher::class,
                [],
                [
                    LaravelTenantDatabaseSwitcher::class,
                    'create',
                ]
            )
        );
        $messagingConfiguration->registerMessageHandler(
            MessageProcessorActivatorBuilder::createForMethod(LaravelTenantDatabaseSwitcher::class, 'switchOn')
                ->withInputChannelName(HeaderBasedMultiTenantConnectionFactory::TENANT_ACTIVATED_CHANNEL_NAME)
        );
        $messagingConfiguration->registerMessageHandler(
            MessageProcessorActivatorBuilder::createForMethod(LaravelTenantDatabaseSwitcher::class, 'switchOff')
                ->withInputChannelName(HeaderBasedMultiTenantConnectionFactory::TENANT_DEACTIVATED_CHANNEL_NAME)
        );
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::LARAVEL_PACKAGE;
    }
}
