<?php

declare(strict_types=1);

namespace Ecotone\Api\Amqp;

use Ecotone\Amqp\AmqpOutboundChannelAdapterBuilder;
use Ecotone\Amqp\AmqpStreamInboundChannelAdapterBuilder;
use Ecotone\Api\Amqp\ErrorCode\AmqpErrorCode;
use Ecotone\Api\ExtensionObject\DelayedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\TimeToLiveMessageChannelBuilder;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Enqueue\EnqueueMessageChannelBuilder;
use Ecotone\Messaging\Channel\TransportTypedMessageChannelBuilder;
use Ecotone\Messaging\Config\ConfigurationException;

/**
 * licence Enterprise
 *
 * Use requires an Ecotone Enterprise licence (see LICENSE-ENTERPRISE; trial: https://ecotone.tech/pricing).
 */
class AmqpStreamChannelBuilder extends EnqueueMessageChannelBuilder implements TransportTypedMessageChannelBuilder, DelayedMessageChannelBuilder, TimeToLiveMessageChannelBuilder
{
    public function supportsDelayedMessages(): bool
    {
        return true;
    }

    public function maximumDelay(): ?Duration
    {
        return null;
    }

    public function supportsTimeToLive(): bool
    {
        return false;
    }

    private string $channelName;
    public readonly string $messageGroupId;

    private function __construct(
        string $channelName,
        string $amqpConnectionReferenceName,
        public readonly string $queueName,
        string $streamOffset,
        ?string $messageGroupId = null
    ) {
        $this->channelName = $channelName;
        $this->messageGroupId = $messageGroupId ?? $channelName;

        parent::__construct(
            AmqpStreamInboundChannelAdapterBuilder::create($this->channelName, $queueName, $streamOffset, $this->messageGroupId, $amqpConnectionReferenceName),
            AmqpOutboundChannelAdapterBuilder::createForDefaultExchange($amqpConnectionReferenceName)
                ->withDefaultRoutingKey($queueName)
                ->withAutoDeclareOnSend(true)
                ->withDefaultPersistentMode(true)
        );
    }

    /**
     * @link https://docs.ecotone.tech/modules/amqp-support-rabbitmq/message-channel#start-position-options
     */
    public static function create(
        string  $channelName,
        string  $startPosition = 'first',
        string  $amqpConnectionReferenceName = AmqpConnectionReference::DEFAULT,
        ?string $queueName = null,
        ?string $messageGroupId = null
    ): self {
        if ($startPosition === 'next') {
            throw ConfigurationException::create("AMQP stream channel `{$channelName}` cannot start at `next`: RabbitMQ delivers a `next` consumer only what is published after it attaches, so every message published before the consumer's first poll, or between two of its runs, is never delivered. Start at `first`, at `last` or at an absolute offset such as `100`; after the first commit the consumer resumes from its committed offset whichever start position it was given.", AmqpErrorCode::StreamChannelStartingAtNext);
        }
        $queueName ??= $channelName;

        return new self($channelName, $amqpConnectionReferenceName, $queueName, $startPosition, $messageGroupId);
    }

    /**
     * @link https://docs.ecotone.tech/modules/amqp-support-rabbitmq/message-channel#prefetch-count
     */
    public function withPrefetchCount(int $prefetchCount): static
    {
        /** @var AmqpStreamInboundChannelAdapterBuilder $inboundAdapter */
        $inboundAdapter = $this->getInboundChannelAdapter();
        $inboundAdapter->withPrefetchCount($prefetchCount);

        return $this;
    }

    /**
     * @link https://docs.ecotone.tech/modules/amqp-support-rabbitmq/message-channel#commit-interval
     */
    public function withCommitInterval(int $commitInterval): static
    {
        /** @var AmqpStreamInboundChannelAdapterBuilder $inboundAdapter */
        $inboundAdapter = $this->getInboundChannelAdapter();
        $inboundAdapter->withCommitInterval($commitInterval);

        return $this;
    }

    public function getMessageChannelName(): string
    {
        return $this->channelName;
    }

    public function transportType(): string
    {
        return 'amqp_stream';
    }

    public function isPollable(): bool
    {
        return true;
    }

    public function isStreamingChannel(): bool
    {
        return true;
    }

    public function __toString()
    {
        return sprintf('AMQP Stream Channel - %s', $this->channelName);
    }

    public function getDefaultFinalFailureStrategy(): FinalFailureStrategy
    {
        return FinalFailureStrategy::RELEASE;
    }
}
