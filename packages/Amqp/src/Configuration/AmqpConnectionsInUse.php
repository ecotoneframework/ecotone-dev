<?php

declare(strict_types=1);

namespace Ecotone\Amqp\Configuration;

use Ecotone\AnnotationFinder\AnnotationFinder;
use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpMessageConsumerConfiguration;
use Ecotone\Api\Amqp\AmqpMessagePublisherConfiguration;
use Ecotone\Api\Amqp\AmqpStreamChannelBuilder;
use Ecotone\Api\Amqp\RabbitConsumer;

/**
 * licence Apache-2.0
 */
final class AmqpConnectionsInUse
{
    /**
     * @param string[] $publishedTo
     * @param string[] $consumedFrom
     */
    private function __construct(private array $publishedTo, private array $consumedFrom)
    {
    }

    /**
     * @param object[] $extensionObjects
     */
    public static function of(array $extensionObjects, AnnotationFinder $annotationFinder): self
    {
        $publishedTo = [];
        $consumedFrom = [];
        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof AmqpBackedMessageChannelBuilder || $extensionObject instanceof AmqpStreamChannelBuilder) {
                $publishedTo[] = $extensionObject->getInboundChannelAdapter()->getConnectionReferenceName();
            } elseif ($extensionObject instanceof AmqpMessagePublisherConfiguration) {
                $publishedTo[] = $extensionObject->getConnectionReference();
            } elseif ($extensionObject instanceof AmqpMessageConsumerConfiguration) {
                $consumedFrom[] = $extensionObject->getConnectionReferenceName();
            }
        }
        foreach ($annotationFinder->findAnnotatedMethods(RabbitConsumer::class) as $annotatedMethod) {
            $consumedFrom[] = $annotatedMethod->getAnnotationForMethod()->getConnectionReference();
        }

        return new self($publishedTo, $consumedFrom);
    }

    public function isAnythingPublished(): bool
    {
        return $this->publishedTo !== [];
    }

    /**
     * @return string[]
     */
    public function referenceNames(): array
    {
        return array_values(array_unique([...$this->publishedTo, ...$this->consumedFrom]));
    }
}
