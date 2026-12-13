<?php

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

declare(strict_types=1);

namespace Ecotone\Dbal\DataProtection;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\Dbal\ExtensionObject\DbalConnectionReference;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Dbal\Configuration\StorageKeptInMemory;
use Ecotone\Dbal\Database\DbalTableManagerReference;
use Ecotone\Dbal\DbalReconnectableConnectionFactory;
use Ecotone\Enqueue\CachedConnectionFactory;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\BootstrapConfiguration;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConsoleInvocationResolver;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\DataProtection\SubjectKeyStoreRegistration;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;

#[ModuleAnnotation]
final class DbalDataProtectionModule extends NoExternalConfigurationModule
{
    private const DATA_SUBJECT_ID_ATTRIBUTE = 'Ecotone\\Api\\DataProtection\\DataSubjectId';

    public function __construct(private bool $keepsSubjectKeys)
    {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self(class_exists(self::DATA_SUBJECT_ID_ATTRIBUTE) && $annotationRegistrationService->findClassesWithAnnotatedProperties(self::DATA_SUBJECT_ID_ATTRIBUTE) !== []);
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        if (! $this->keepsSubjectKeys || StorageKeptInMemory::resolvedFrom($extensionObjects)->subjectKeys) {
            return;
        }
        $connectionReference = self::connectionReferenceOf($extensionObjects);
        $bootstrap = ExtensionObjectResolver::resolveUnique(className: BootstrapConfiguration::class, extensionObjects: $extensionObjects, default: BootstrapConfiguration::createWithDefaults());
        $messagingConfiguration->registerServiceDefinition(SubjectKeysTableManager::class, new Definition(SubjectKeysTableManager::class, [
            ConsoleInvocationResolver::resolveConsolePrefix($bootstrap),
            $connectionReference,
        ]));
        $messagingConfiguration->registerServiceDefinition(DbalSubjectKeyStore::class, new Definition(DbalSubjectKeyStore::class, [
            CachedConnectionFactory::registerIn(configuration: $messagingConfiguration, connectionKey: $connectionReference, reconnectableConnectionFactory: DbalReconnectableConnectionFactory::definitionFor($connectionReference)),
            new Reference(SubjectKeysTableManager::class),
        ]));
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        return $this->keepsSubjectKeys && ! StorageKeptInMemory::resolvedFrom($serviceExtensions)->subjectKeys
            ? [new DbalTableManagerReference(SubjectKeysTableManager::class, self::connectionReferenceOf($serviceExtensions)), new SubjectKeyStoreRegistration(DbalSubjectKeyStore::class)]
            : [];
    }

    private static function connectionReferenceOf(array $extensionObjects): string
    {
        $configuration = ExtensionObjectResolver::resolveUnique(className: DbalConfiguration::class, extensionObjects: $extensionObjects, default: DbalConfiguration::createWithDefaults());

        return $configuration->defaultConnectionReferenceNames[0] ?? DbalConnectionReference::DEFAULT;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }
}
