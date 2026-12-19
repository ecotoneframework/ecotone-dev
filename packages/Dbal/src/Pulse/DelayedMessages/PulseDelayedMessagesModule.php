<?php

declare(strict_types=1);

namespace Ecotone\Dbal\Pulse\DelayedMessages;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\Dbal\ExtensionObject\DbalBackedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\DistributedBusHeader;
use Ecotone\Api\Gateway\EcotoneClockInterface;
use Ecotone\Api\Pulse\PulseConfiguration;
use Ecotone\Dbal\Database\EnqueueTableManager;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\AllHeadersBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\HeaderBuilder;
use Ecotone\Messaging\Handler\Processor\MethodInvoker\Converter\ReferenceBuilder;
use Ecotone\Messaging\Handler\ServiceActivator\MessageProcessorActivatorBuilder;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseRequest;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseRequestBodyBuilder;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseSnapshot;

#[ModuleAnnotation]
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
 *
 * @internal
 */
final class PulseDelayedMessagesModule extends NoExternalConfigurationModule implements AnnotationModule
{
    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        return new self();
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        if (ExtensionObjectResolver::resolve(PulseConfiguration::class, $extensionObjects) === [] || ! $messagingConfiguration->isRunningForEnterpriseLicence()) {
            return;
        }

        $delayedMessagesByChannel = [];
        foreach (ExtensionObjectResolver::resolve(MessageChannelBuilder::class, $extensionObjects) as $channelBuilder) {
            if ($channelBuilder instanceof DbalBackedMessageChannelBuilder) {
                $delayedMessagesByChannel[$channelBuilder->getMessageChannelName()] = new Definition(DbalDelayedMessages::class, [
                    new Reference($channelBuilder->connectionReferenceName),
                    new Reference(EnqueueTableManager::referenceFor($channelBuilder->connectionReferenceName)),
                    new Reference(EcotoneClockInterface::class),
                ]);
            }
        }
        ksort($delayedMessagesByChannel);

        $messagingConfiguration->registerServiceDefinition(PulseDelayedMessages::class, new Definition(PulseDelayedMessages::class, [
            $delayedMessagesByChannel,
            ExtensionObjectResolver::resolveUnique(className: ServiceConfiguration::class, extensionObjects: $extensionObjects, default: ServiceConfiguration::createWithDefaults())->serviceName,
        ]));
        $messagingConfiguration->registerMessageHandler(
            MessageProcessorActivatorBuilder::createForMethod(PulseDelayedMessages::class, $interfaceToCallRegistry->getFor(PulseDelayedMessages::class, 'list'))
                ->withInputChannelName(PulseDelayedMessages::ROUTING_KEY)
                ->withMethodParameterConverters([
                    PulseRequestBodyBuilder::create('payload'),
                    HeaderBuilder::createOptional('sourceService', DistributedBusHeader::DISTRIBUTED_SOURCE_SERVICE_NAME),
                    AllHeadersBuilder::createWith('headers'),
                    HeaderBuilder::createOptional('queryId', PulseRequest::QUERY_ID_HEADER),
                    ReferenceBuilder::create('snapshot', PulseSnapshot::class),
                ])
        );
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::DBAL_PACKAGE;
    }
}
