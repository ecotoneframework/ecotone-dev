<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Consumer;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Dbal\ExtensionObject\DbalConfiguration;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Lite\Test\Configuration\ConsumerPositionTrackerConfigured;
use Ecotone\Lite\Test\Configuration\ConsumerPositionTrackerProvidedByApplication;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Consumer\ConsumerPositionTracker;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;

/**
 * licence Apache-2.0
 */
#[ModuleAnnotation]
final class DbalConsumerPositionModule extends NoExternalConfigurationModule implements AnnotationModule
{
    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self();
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        if (ExtensionObjectResolver::contains(ConsumerPositionTrackerProvidedByApplication::class, $extensionObjects)) {
            return;
        }

        $dbalConfiguration = ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $extensionObjects, DbalConfiguration::createWithDefaults());

        if ($this->keepsPositionsInTheDocumentStore($dbalConfiguration)) {
            $messagingConfiguration->registerServiceDefinition(
                ConsumerPositionTracker::class,
                new Definition(DbalConsumerPositionTracker::class, [
                    new Reference($dbalConfiguration->dbalDocumentStoreReference),
                ])
            );
        }
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        return $this->keepsPositionsInTheDocumentStore(ExtensionObjectResolver::resolveUnique(DbalConfiguration::class, $serviceExtensions, DbalConfiguration::createWithDefaults()))
            ? [new ConsumerPositionTrackerConfigured()]
            : [];
    }

    private function keepsPositionsInTheDocumentStore(DbalConfiguration $dbalConfiguration): bool
    {
        return $dbalConfiguration->consumerPositionTrackingEnabled && $dbalConfiguration->enableDbalDocumentStore;
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }
}
