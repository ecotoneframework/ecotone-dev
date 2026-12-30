<?php

declare(strict_types=1);

namespace Ecotone\Kafka\Configuration;

use Ecotone\AnnotationFinder\AnnotatedMethod;
use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Api\Gateway\MessagePublisher;
use Ecotone\Api\Kafka\KafkaBrokerConfiguration;
use Ecotone\Api\Kafka\KafkaConsumer;
use Ecotone\Api\Kafka\KafkaConsumerConfiguration;
use Ecotone\Api\Kafka\KafkaMessageChannelBuilder;
use Ecotone\Api\Kafka\KafkaPublisherConfiguration;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Kafka\Inbound\KafkaInboundChannelAdapterBuilder;
use Ecotone\Kafka\Outbound\KafkaOutboundChannelAdapterBuilder;
use Ecotone\Messaging\Channel\DeliveryConfirmation\Config\DeferredPublishingGatewayRegistration;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ExtensionObjectResolver;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\NoExternalConfigurationModule;
use Ecotone\Messaging\Config\Annotation\ModuleConfiguration\ScheduledPulseFeatures;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\ExpressionEvaluationService;
use Ecotone\Messaging\Handler\Gateway\GatewayProxyBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeaderBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeadersBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayHeaderValueBuilder;
use Ecotone\Messaging\Handler\Gateway\ParameterToMessageConverter\GatewayPayloadBuilder;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Handler\Logger\LoggingGateway;
use Ecotone\Messaging\Support\LicensingException;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseConsumerFeature;
use Ecotone\Modelling\MessageHandling\Distribution\Pulse\PulseFeature;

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
 * @link https://www.confluent.io/blog/how-to-send-messages-with-librdkafka/  Details about producing messages
 * @link https://github.com/confluentinc/librdkafka/wiki/FAQ#why-is-there-no-sync-produce-interface general faq on librdkafka
 */
#[ModuleAnnotation]
final class KafkaModule extends NoExternalConfigurationModule implements AnnotationModule
{
    /**
     * @param KafkaConsumer[] $kafkaConsumers
     * @param AnnotatedMethod[] $kafkaConsumersAnnotatedMethods
     */
    private function __construct(
        private array $kafkaConsumers,
        private array $kafkaConsumersAnnotatedMethods,
    ) {
    }

    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        $kafkaConsumers = [];
        $kafkaConsumersAnnotatedMethods = [];
        foreach ($annotationRegistrationService->findAnnotatedMethods(KafkaConsumer::class) as $annotatedMethod) {
            /** @var KafkaConsumer $kafkaConsumer */
            $kafkaConsumer = $annotatedMethod->getAnnotationForMethod();

            $kafkaConsumers[$kafkaConsumer->getEndpointId()] = $kafkaConsumer;
            $kafkaConsumersAnnotatedMethods[] = $annotatedMethod;
        }

        return new self($kafkaConsumers, $kafkaConsumersAnnotatedMethods);
    }

    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $this->refuseKafkaUsedWithoutLicence($messagingConfiguration, $extensionObjects);

        $serviceConfiguration = ExtensionObjectResolver::resolveUnique(ServiceConfiguration::class, $extensionObjects, ServiceConfiguration::createWithDefaults());
        $consumerConfigurations = [];
        $topicConfigurations = [];
        $topicReferenceMapping = [];
        $publisherConfigurations = [];
        $kafkaBrokerConfigurations = [];
        $kafkaConsumers = $this->kafkaConsumers;

        // Validate that message group IDs are unique across channels
        $messageGroupIdToChannelMap = [];
        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof KafkaMessageChannelBuilder) {
                $messageGroupId = $extensionObject->messageGroupId;
                $channelName = $extensionObject->getMessageChannelName();

                if (isset($messageGroupIdToChannelMap[$messageGroupId])) {
                    throw ConfigurationException::create(
                        "Message group ID '{$messageGroupId}' is already used by channel '{$messageGroupIdToChannelMap[$messageGroupId]}'. " .
                        'Each Message Channel must have a unique message group ID to maintain processing isolation. ' .
                        "Channel '{$channelName}' is trying to use the same message group ID.",
                        MessagingErrorCode::MessageGroupIdAlreadyUsed
                    );
                }

                $messageGroupIdToChannelMap[$messageGroupId] = $channelName;
            }
        }

        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof KafkaMessageChannelBuilder) {
                $kafkaConsumers[$extensionObject->getMessageChannelName()] = new KafkaConsumer(
                    $extensionObject->getMessageChannelName(),
                    $extensionObject->topicName,
                    $extensionObject->messageGroupId,
                );

                $publisherConfigurations[$extensionObject->getMessageChannelName()] = KafkaPublisherConfiguration::createWithDefaults(
                    $extensionObject->topicName,
                    MessagePublisher::class . '::' . $extensionObject->getMessageChannelName(),
                )
                    ->withHeaderMapper($extensionObject->getHeaderMapper())
                    ->withHighThroughputPublishing($extensionObject->isBatchPublishingEnabled(), $extensionObject->isNonBlockingConfirmationEnabled(), $extensionObject->getConfirmationTimeout());
            }
        }

        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof KafkaConsumerConfiguration) {
                $consumerConfigurations[$extensionObject->getEndpointId()] = $extensionObject;
            } elseif ($extensionObject instanceof TopicConfiguration) {
                $topicConfigurations[$extensionObject->getTopicName()] = $extensionObject;
                $topicReferenceMapping[$extensionObject->referenceName] = $extensionObject->getTopicName();
            } elseif ($extensionObject instanceof KafkaPublisherConfiguration) {
                $publisherConfigurations[$this->getPublisherEndpointId($extensionObject->getReferenceName())] = $extensionObject;
                $this->registerMessagePublisher($messagingConfiguration, $extensionObject, $serviceConfiguration);
            }
        }

        foreach ($consumerConfigurations as $consumerConfiguration) {
            $kafkaBrokerConfigurations[$consumerConfiguration->getBrokerConfigurationReference()] = Reference::to($consumerConfiguration->getBrokerConfigurationReference());
        }
        foreach ($publisherConfigurations as $publisherReference => $publisherConfiguration) {
            $publisherConfiguration = $this->withTheDeliveryTimeoutsOfItsTopic($publisherConfiguration, $topicConfigurations[$topicReferenceMapping[$publisherConfiguration->defaultTopicName] ?? $publisherConfiguration->defaultTopicName] ?? null);
            $publisherConfigurations[$publisherReference] = $publisherConfiguration;
            $publisherConfiguration->verifyDeliveryTimeouts();
            $kafkaBrokerConfigurations[$publisherConfiguration->brokerConfigurationReference] = Reference::to($publisherConfiguration->brokerConfigurationReference);
        }
        if ($kafkaConsumers !== [] && ! array_key_exists(KafkaBrokerConfiguration::class, $kafkaBrokerConfigurations)) {
            $kafkaBrokerConfigurations[KafkaBrokerConfiguration::class] = Reference::to(KafkaBrokerConfiguration::class);
        }

        foreach ($this->kafkaConsumersAnnotatedMethods as $kafkaConsumerAnnotatedMethod) {
            /** @var KafkaConsumer $kafkaConsumer */
            $kafkaConsumer = $kafkaConsumerAnnotatedMethod->getAnnotationForMethod();

            $messagingConfiguration->registerConsumer(
                KafkaInboundChannelAdapterBuilder::create(
                    channelName: $kafkaConsumer->getEndpointId(),
                    requestChannelName: $kafkaConsumer->getEndpointId(),
                )
                    ->withTopics($kafkaConsumer->getTopics())
                    ->withFinalFailureStrategy($kafkaConsumer->getFinalFailureStrategy())
                    ->withCommitInterval($kafkaConsumer->commitIntervalInMessages)
                    ->withEndpointAnnotations($kafkaConsumerAnnotatedMethod->getAllAnnotationDefinitions())
            );
        }

        $messagingConfiguration->registerServiceDefinition(
            KafkaAdmin::class,
            Definition::createFor(KafkaAdmin::class, [
                $kafkaConsumers,
                $consumerConfigurations,
                $topicConfigurations,
                $publisherConfigurations,
                $kafkaBrokerConfigurations,
                $topicReferenceMapping,
                Reference::to(LoggingGateway::class),
                Reference::to(ExpressionEvaluationService::REFERENCE),
            ])
        );
    }

    /**
     * @param object[] $extensionObjects
     */
    private function refuseKafkaUsedWithoutLicence(Configuration $messagingConfiguration, array $extensionObjects): void
    {
        if ($messagingConfiguration->isRunningForEnterpriseLicence()) {
            return;
        }

        $usages = array_map(fn (KafkaConsumer $kafkaConsumer) => "#[KafkaConsumer] `{$kafkaConsumer->getEndpointId()}`", array_values($this->kafkaConsumers));
        foreach ($extensionObjects as $extensionObject) {
            $usages[] = match (true) {
                $extensionObject instanceof KafkaMessageChannelBuilder => "KafkaMessageChannelBuilder for channel `{$extensionObject->getMessageChannelName()}`",
                $extensionObject instanceof KafkaConsumerConfiguration => "KafkaConsumerConfiguration for `{$extensionObject->getEndpointId()}`",
                $extensionObject instanceof TopicConfiguration => "TopicConfiguration for topic `{$extensionObject->getTopicName()}`",
                $extensionObject instanceof KafkaPublisherConfiguration => "KafkaPublisherConfiguration `{$extensionObject->getReferenceName()}`",
                default => null,
            };
        }
        $usages = array_filter($usages);
        if ($usages === []) {
            return;
        }

        throw LicensingException::create(
            'Kafka is used here (' . implode(', ', $usages) . '), but the Kafka module is available only with Ecotone Enterprise licence. '
            . "Pass the licence key - licenceKey in your framework's Ecotone configuration, or EcotoneLite::bootstrapFlowTesting(..., licenceKey: '...') in a test - "
            . 'or remove the Kafka configuration listed. See https://docs.ecotone.tech/enterprise for details.',
            LicenceErrorCode::Kafka
        );
    }

    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        if (! PulseFeature::isReportedFor($serviceExtensions)) {
            return [];
        }

        return [...array_map(
            static fn (KafkaConsumer $kafkaConsumer): PulseConsumerFeature => $kafkaConsumer->getFinalFailureStrategy() === FinalFailureStrategy::STOP
                ? PulseConsumerFeature::defaultFor($kafkaConsumer->getEndpointId(), 'Final failure strategy', FinalFailureStrategy::STOP->value)
                : PulseConsumerFeature::forConsumer($kafkaConsumer->getEndpointId(), 'Final failure strategy', $kafkaConsumer->getFinalFailureStrategy()->value),
            array_values(array_filter($this->kafkaConsumers, static fn (KafkaConsumer $kafkaConsumer): bool => ! ScheduledPulseFeatures::stopsOnError($serviceExtensions, $kafkaConsumer->getEndpointId()))),
        ), PulseFeature::messagePublishers(
            package: ModulePackageList::KAFKA_PACKAGE,
            broker: 'Kafka',
            publishers: array_map(
                static fn (KafkaPublisherConfiguration $publisher): string => sprintf("%s: topic '%s'%s", PulseFeature::shortNameOf($publisher->getReferenceName()), $publisher->defaultTopicName, $publisher->isBatchPublishingEnabled() ? ', batch publishing' : ''),
                ExtensionObjectResolver::resolve(KafkaPublisherConfiguration::class, $serviceExtensions),
            ),
            configuration: "KafkaPublisherConfiguration::createWithDefaults(topicName: 'orders')",
        )];
    }

    public function getModulePackageName(): string
    {
        return 'kafka';
    }

    private function withTheDeliveryTimeoutsOfItsTopic(KafkaPublisherConfiguration $publisherConfiguration, ?TopicConfiguration $topicConfiguration): KafkaPublisherConfiguration
    {
        $timeoutsOfTheTopic = array_diff_key(
            array_intersect_key($topicConfiguration?->getConfiguration() ?? [], array_flip(['message.timeout.ms', 'request.timeout.ms'])),
            $publisherConfiguration->getConfiguration(),
        );
        if ($timeoutsOfTheTopic === []) {
            return $publisherConfiguration;
        }

        $publisherConfiguration = clone $publisherConfiguration;
        foreach ($timeoutsOfTheTopic as $deliveryTimeout => $value) {
            $publisherConfiguration->setConfiguration($deliveryTimeout, $value);
        }

        return $publisherConfiguration;
    }

    private function registerMessagePublisher(Configuration $messagingConfiguration, KafkaPublisherConfiguration $extensionObject, ServiceConfiguration $applicationConfiguration): void
    {
        $mediaType = $extensionObject->getOutputDefaultConversionMediaType() ?? $applicationConfiguration->defaultSerializationMediaType;

        $messagingConfiguration
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($extensionObject->getReferenceName(), MessagePublisher::class, 'send', $extensionObject->getReferenceName())
                    ->withParameterConverters([
                        GatewayPayloadBuilder::create('data'),
                        GatewayHeaderBuilder::create('sourceMediaType', MessageHeaders::CONTENT_TYPE),
                    ])
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($extensionObject->getReferenceName(), MessagePublisher::class, 'sendWithMetadata', $extensionObject->getReferenceName())
                    ->withParameterConverters([
                        GatewayPayloadBuilder::create('data'),
                        GatewayHeadersBuilder::create('metadata'),
                        GatewayHeaderBuilder::create('sourceMediaType', MessageHeaders::CONTENT_TYPE),
                    ])
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($extensionObject->getReferenceName(), MessagePublisher::class, 'convertAndSend', $extensionObject->getReferenceName())
                    ->withParameterConverters([
                        GatewayPayloadBuilder::create('data'),
                        GatewayHeaderValueBuilder::create(MessageHeaders::CONTENT_TYPE, MediaType::APPLICATION_X_PHP),
                    ])
            )
            ->registerGatewayBuilder(
                GatewayProxyBuilder::create($extensionObject->getReferenceName(), MessagePublisher::class, 'convertAndSendWithMetadata', $extensionObject->getReferenceName())
                    ->withParameterConverters([
                        GatewayPayloadBuilder::create('data'),
                        GatewayHeadersBuilder::create('metadata'),
                        GatewayHeaderValueBuilder::create(MessageHeaders::CONTENT_TYPE, MediaType::APPLICATION_X_PHP),
                    ])
            )
            ->registerMessageHandler(
                KafkaOutboundChannelAdapterBuilder::create(
                    $this->getPublisherEndpointId($extensionObject->getReferenceName())
                )
                    ->withInputChannelName($extensionObject->getReferenceName())
                    ->withHeaderMapper($extensionObject->getHeaderMapper())
                    ->withDefaultConversionMediaType($mediaType)
            );

        DeferredPublishingGatewayRegistration::registerFor($messagingConfiguration, $extensionObject->getReferenceName(), $extensionObject->isNonBlockingConfirmationEnabled());
    }

    private function getPublisherEndpointId(string $referenceName): string
    {
        return $referenceName . '.handler';
    }
}
