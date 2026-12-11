<?php

declare(strict_types=1);

namespace Ecotone\Amqp\Transaction;

use Ecotone\Api\Amqp\AmqpBackedMessageChannelBuilder;
use Ecotone\Api\Amqp\AmqpConfiguration;
use Ecotone\Api\Amqp\AmqpConnectionReference;
use Ecotone\Api\Amqp\AmqpMessagePublisherConfiguration;
use Ecotone\Api\Amqp\AmqpStreamChannelBuilder;

/**
 * licence Apache-2.0
 */
final class AmqpTransactionConnections
{
    /**
     * @param object[] $extensionObjects
     * @return string[]
     */
    public static function referenceNamesFor(AmqpConfiguration $amqpConfiguration, array $extensionObjects): array
    {
        return $amqpConfiguration->defaultConnectionReferenceNames
            ?: self::referenceNamesOfQueuesPublishedTo($extensionObjects)
            ?: self::referenceNamesOfStreamChannels($extensionObjects)
            ?: [AmqpConnectionReference::DEFAULT];
    }

    /**
     * @param object[] $extensionObjects
     * @return string[]
     */
    private static function referenceNamesOfQueuesPublishedTo(array $extensionObjects): array
    {
        $referenceNames = [];
        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof AmqpBackedMessageChannelBuilder) {
                $referenceNames[] = $extensionObject->getInboundChannelAdapter()->getConnectionReferenceName();
            } elseif ($extensionObject instanceof AmqpMessagePublisherConfiguration) {
                $referenceNames[] = $extensionObject->getConnectionReference();
            }
        }

        return array_values(array_unique($referenceNames));
    }

    /**
     * @param object[] $extensionObjects
     * @return string[]
     */
    private static function referenceNamesOfStreamChannels(array $extensionObjects): array
    {
        $referenceNames = [];
        foreach ($extensionObjects as $extensionObject) {
            if ($extensionObject instanceof AmqpStreamChannelBuilder) {
                $referenceNames[] = $extensionObject->getInboundChannelAdapter()->getConnectionReferenceName();
            }
        }

        return array_values(array_unique($referenceNames));
    }
}
