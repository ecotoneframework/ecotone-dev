<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Database;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ConsoleCommand;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Attribute\WithoutDatabaseTransaction;
use Ecotone\Api\Console\ConsoleWriter;
use Ecotone\Api\Dbal\ExtensionObject\DatabaseSetupManager;
use Ecotone\Api\Dbal\ExtensionObject\DatabaseSetupManagerRegistry;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\Dbal\ExtensionObject\MultiTenantConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Messaging\ConfiguredMessagingSystem;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Dbal\Database\Pulse\PulseSetupStatus;
use Ecotone\Dbal\Database\Pulse\PulseTenantSetupStatus;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\Lite\Test\DatabaseTablesSetUpReference;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ConsoleCommandModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\Container\AttributeDefinition;
use Ecotone\Messaging\Config\Container\Compiler\ContainerImplementation;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\InterfaceToCallReference;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseSnapshotSectionRegistration;
use Ecotone\Projecting\ProjectionOperations;

#[ModuleAnnotation]
/**
 * Module that collects DbalTableManager extension objects and registers database setup commands.
 *
 * licence Apache-2.0
 */
final class DatabaseSetupModule implements AnnotationModule
{
    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self();
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(
            DbalConfiguration::class,
            $extensionObjects,
            DbalConfiguration::createWithDefaults()
        );

        $tableManagerReferences = ExtensionObjectResolver::resolve(DbalTableManagerReference::class, $extensionObjects);

        $defaultConnectionReference = $dbalConfiguration->defaultConnectionReferenceNames[0] ?? DbalConnectionReference::DEFAULT;

        $tableManagerRefsByConnection = [$defaultConnectionReference => []];
        foreach ($tableManagerReferences as $tableManagerReference) {
            $tableManagerRefsByConnection[$tableManagerReference->getConnectionReferenceName()][] = new Reference($tableManagerReference->getReferenceName());
        }

        $managerReferencesByConnection = [];
        foreach ($tableManagerRefsByConnection as $connectionReferenceName => $tableManagerRefs) {
            $setupManagerReferenceName = self::setupManagerReferenceName($connectionReferenceName);
            $managerReferencesByConnection[$connectionReferenceName] = new Reference($setupManagerReferenceName);

            $messagingConfiguration->registerServiceDefinition(
                $setupManagerReferenceName,
                new Definition(DatabaseSetupManager::class, [
                    new Definition(DbalReconnectableConnectionFactory::class, [
                        new Reference($connectionReferenceName),
                        new Reference(EcotoneClockInterface::class),
                    ]),
                    $tableManagerRefs,
                ])
            );
        }

        $messagingConfiguration->registerServiceDefinition(
            DatabaseSetupManager::class,
            new Reference(self::setupManagerReferenceName($defaultConnectionReference))
        );

        $multiTenantConfigurations = ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects);
        $connectionFactories = [];
        foreach (array_keys($tableManagerRefsByConnection) as $connectionReferenceName) {
            $connectionFactories[$connectionReferenceName] = new Reference($connectionReferenceName, ContainerImplementation::NULL_ON_INVALID_REFERENCE);
        }
        $messagingConfiguration->registerServiceDefinition(
            DbalDatabaseTablesSetUp::class,
            new Definition(DbalDatabaseTablesSetUp::class, [
                $connectionFactories,
                $tableManagerRefsByConnection,
                new Reference(EcotoneClockInterface::class),
                new Reference(ProjectionOperations::class),
                self::tenantsByHeader($multiTenantConfigurations),
                $multiTenantConfigurations === [] || array_filter($multiTenantConfigurations, static fn (MultiTenantConfiguration $configuration): bool => $configuration->defaultConnectionName !== null) !== [],
            ])
        );

        $messagingConfiguration->registerServiceDefinition(
            DatabaseSetupManagerRegistry::class,
            new Definition(DatabaseSetupManagerRegistry::class, [$managerReferencesByConnection])
        );

        $messagingConfiguration->registerServiceDefinition(
            PulseSetupStatus::class,
            new Definition(PulseSetupStatus::class, [
                new Reference(ConfiguredMessagingSystem::class),
                array_map(static fn (MultiTenantConfiguration $configuration): string => $configuration->getReferenceName(), ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects)),
            ])
        );

        $messagingConfiguration->registerServiceDefinition(
            PulseTenantSetupStatus::class,
            new Definition(PulseTenantSetupStatus::class, [
                new Reference(ConfiguredMessagingSystem::class),
                array_values(array_filter(
                    array_map(static fn (MultiTenantConfiguration $configuration): string => $configuration->getReferenceName(), ExtensionObjectResolver::resolve(MultiTenantConfiguration::class, $extensionObjects)),
                    static fn (string $connectionReferenceName): bool => isset($managerReferencesByConnection[$connectionReferenceName])
                )),
            ])
        );

        $messagingConfiguration->registerServiceDefinition(
            DatabaseSetupCommand::class,
            new Definition(DatabaseSetupCommand::class, [
                new Reference(DatabaseSetupManagerRegistry::class),
                new Reference(ConsoleWriter::class),
                new Reference(LoggingGateway::class),
                array_map(static fn (DatabaseSetupNotice $notice): string => $notice->message, ExtensionObjectResolver::resolve(DatabaseSetupNotice::class, $extensionObjects)),
            ])
        );

        $messagingConfiguration->registerServiceDefinition(
            DatabaseDeleteCommand::class,
            new Definition(DatabaseDeleteCommand::class, [
                new Reference(DatabaseSetupManagerRegistry::class),
            ])
        );

        $this->registerConsoleCommand(
            'setup',
            'ecotone:migration:database:setup',
            DatabaseSetupCommand::class,
            $messagingConfiguration,
            $interfaceToCallRegistry,
            'Creates database tables required by Ecotone'
        );

        $this->registerConsoleCommand(
            'delete',
            'ecotone:migration:database:delete',
            DatabaseDeleteCommand::class,
            $messagingConfiguration,
            $interfaceToCallRegistry,
            'Drops database tables created by Ecotone'
        );
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        $extensions = [new DatabaseTablesSetUpReference(DbalDatabaseTablesSetUp::class)];
        if (ExtensionObjectResolver::resolve(PulseConfiguration::class, $serviceExtensions) !== []) {
            $extensions[] = new PulseSnapshotSectionRegistration(sectionName: 'setup', serviceReference: PulseSetupStatus::class, tenantScoped: false);
            $extensions[] = new PulseSnapshotSectionRegistration(sectionName: 'setup', serviceReference: PulseTenantSetupStatus::class, tenantScoped: true);
        }

        return $extensions;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }

    private static function setupManagerReferenceName(string $connectionReferenceName): string
    {
        return DatabaseSetupManager::class . '.' . $connectionReferenceName;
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

        $messageHandlerBuilder = $messageHandlerBuilder->withEndpointAnnotations([
            new AttributeDefinition(ConsoleCommand::class, [$commandName]),
            new AttributeDefinition(WithoutDatabaseTransaction::class),
        ]);

        $configuration
            ->registerMessageHandler($messageHandlerBuilder)
            ->registerConsoleCommand($oneTimeCommandConfiguration);
    }

    /**
     * @param MultiTenantConfiguration[] $multiTenantConfigurations
     * @return array<string, string[]>
     */
    private static function tenantsByHeader(array $multiTenantConfigurations): array
    {
        $tenantsByHeader = [];
        foreach ($multiTenantConfigurations as $configuration) {
            $tenantsByHeader[$configuration->tenantHeaderName] = array_values(array_unique([
                ...($tenantsByHeader[$configuration->tenantHeaderName] ?? []),
                ...array_map('strval', array_keys($configuration->tenantToConnectionMapping)),
            ]));
        }

        return $tenantsByHeader;
    }
}
