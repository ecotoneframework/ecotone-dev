<?php

declare(strict_types=1);

namespace Ecotone\Api\Amqp;

use Attribute;
use Ecotone\Api\Amqp\ErrorCode\AmqpErrorCode;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Messaging\Attribute\MessageConsumer;
use Ecotone\Messaging\Config\Container\DefinedObject;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Support\Assert;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
#[Attribute]
final class RabbitConsumer extends MessageConsumer implements DefinedObject
{
    public function __construct(
        string $endpointId,
        private string $queueName,
        private FinalFailureStrategy $finalFailureStrategy = FinalFailureStrategy::STOP,
        private string $connectionReference = AmqpConnectionReference::DEFAULT,
    ) {
        Assert::notNullAndEmpty($queueName, "Queue name can't be empty", code: AmqpErrorCode::ConsumerQueueNameEmpty);

        parent::__construct($endpointId);
    }

    public function getQueueName(): string
    {
        return $this->queueName;
    }

    public function getConnectionReference(): string
    {
        return $this->connectionReference;
    }

    public function getFinalFailureStrategy(): FinalFailureStrategy
    {
        return $this->finalFailureStrategy;
    }

    public function getDefinition(): Definition
    {
        return new Definition(
            self::class,
            [
                $this->getEndpointId(),
                $this->queueName,
                $this->finalFailureStrategy,
                $this->connectionReference,
            ]
        );
    }
}
