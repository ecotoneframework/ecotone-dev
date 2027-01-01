<?php

declare(strict_types=1);

namespace Ecotone\Amqp\Configuration;

use Ecotone\Amqp\AmqpAdmin;
use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpBinding;
use Ecotone\Api\Amqp\AmqpExchange;
use Ecotone\Api\Amqp\AmqpQueue;
use Ecotone\Api\Amqp\AmqpStreamChannelBuilder;
use Ecotone\Api\Amqp\RabbitConsumer;
use Ecotone\Api\Attribute\ModuleAnnotation;
use Ecotone\Api\ErrorCode\LicenceErrorCode;
use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\ExtensionObject\ModulePackageList;
use Ecotone\Api\ExtensionObject\ServiceConfiguration;
use Ecotone\Enqueue\DefaultTimeToLiveOnChannels;
use Ecotone\Messaging\Config\Annotation\AnnotationModule;
use Ecotone\Messaging\Config\Configuration;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\DefinitionHelper;
use Ecotone\Messaging\Config\ModuleReferenceSearchService;
use Ecotone\Messaging\Handler\InterfaceToCallRegistry;
use Ecotone\Messaging\Support\LicensingException;

#[ModuleAnnotation]
/**
 * licence Apache-2.0
 */
final class AmqpModule implements AnnotationModule
{
    /**
     * @param AmqpQueue[] $amqpQueuesFromMessageConsumers
     */
    private function __construct(private array $amqpQueuesFromMessageConsumers)
    {
    }

    /**
     * @inheritDoc
     */
    public static function create(AnnotationFinder $annotationRegistrationService, InterfaceToCallRegistry $interfaceToCallRegistry): static
    {
        $amqpQueues = [];
        foreach ($annotationRegistrationService->findAnnotatedMethods(RabbitConsumer::class) as $annotatedMethod) {
            /** @var RabbitConsumer $amqpConsumer */
            $amqpConsumer = $annotatedMethod->getAnnotationForMethod();

            $amqpQueues[] = AmqpQueue::createWith($amqpConsumer->getQueueName());
        }

        return new self(
            $amqpQueues,
        );
    }

    /**
     * @inheritDoc
     */
    public function prepare(Configuration $messagingConfiguration, array $extensionObjects, ModuleReferenceSearchService $moduleReferenceSearchService, InterfaceToCallRegistry $interfaceToCallRegistry): void
    {
        $amqpExchanges = [];
        $amqpQueues = [];
        $amqpBindings = [];
        $hasAmqpStreamChannelBuilder = false;

        // Validate that message group IDs are unique across channels
        $messageGroupIdToChannelMap = [];
        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof AmqpStreamChannelBuilder) {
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

        // First, collect all explicit AmqpQueue configurations
        $explicitQueueNames = [];
        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof AmqpQueue) {
                $amqpQueues[] = $extensionObject;
                $explicitQueueNames[$extensionObject->getQueueName()] = true;
            } elseif ($extensionObject instanceof AmqpExchange) {
                $amqpExchanges[] = $extensionObject;
            } elseif ($extensionObject instanceof AmqpBinding) {
                $amqpBindings[] = $extensionObject;
            }
        }

        // Then, process channel builders and only auto-create queues if not explicitly configured
        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof AmqpBackedMessageChannelBuilder) {
                if (! isset($explicitQueueNames[$extensionObject->getQueueName()])) {
                    $amqpQueues[] = AmqpQueue::createWith($extensionObject->getQueueName());
                }
            } elseif ($extensionObject instanceof AmqpStreamChannelBuilder) {
                $hasAmqpStreamChannelBuilder = true;
                if (! isset($explicitQueueNames[$extensionObject->queueName])) {
                    $amqpQueues[] = AmqpQueue::createStreamQueue($extensionObject->queueName);
                }
            }
        }

        if ($hasAmqpStreamChannelBuilder && ! $messagingConfiguration->isRunningForEnterpriseLicence()) {
            throw LicensingException::create('AmqpStreamChannelBuilder is available only with Ecotone Enterprise licence. See https://docs.ecotone.tech/enterprise for details.', LicenceErrorCode::AmqpStreamChannel);
        }

        DefaultTimeToLiveOnChannels::refuseUnsupported(AmqpStreamChannelBuilder::class, $extensionObjects);

        foreach ($this->amqpQueuesFromMessageConsumers as $amqpQueue) {
            foreach ($amqpQueues as $queue) {
                if ($queue->getQueueName() === $amqpQueue->getQueueName()) {
                    continue 2;
                }
            }
            $amqpQueues[] = $amqpQueue;
        }

        $messagingConfiguration->registerServiceDefinition(AmqpAdmin::REFERENCE_NAME, DefinitionHelper::buildDefinitionFromInstance(
            AmqpAdmin::createWith(
                $amqpExchanges,
                $amqpQueues,
                $amqpBindings
            )
        ));
    }

    /**
     * @inheritDoc
     */
    public function getModuleExtensions(ServiceConfiguration $serviceConfiguration, array $serviceExtensions): array
    {
        return [];
    }

    public function getModulePackageName(): string
    {
        return ModulePackageList::AMQP_PACKAGE;
    }
}
