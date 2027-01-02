<?php

namespace Ecotone\Enqueue;

use Ecotone\Api\ErrorCode\HandlerAttributeErrorCode;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\TimeToLiveMessageChannelBuilder;
use Ecotone\Messaging\Channel\FinalFailureStrategyChannelBuilder;
use Ecotone\Messaging\Channel\HighThroughputPublishingChannelBuilder;
use Ecotone\Messaging\Channel\MessageChannelWithSerializationBuilder;
use Ecotone\Messaging\Config\ConfigurationException;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\MessageConverter\HeaderMapper;

/**
 * licence Apache-2.0
 */
abstract class EnqueueMessageChannelBuilder implements MessageChannelWithSerializationBuilder, FinalFailureStrategyChannelBuilder, HighThroughputPublishingChannelBuilder
{
    protected EnqueueInboundChannelAdapterBuilder $inboundChannelAdapter;
    protected EnqueueOutboundChannelAdapterBuilder $outboundChannelAdapter;

    public function __construct(EnqueueInboundChannelAdapterBuilder $inboundChannelAdapterBuilder, EnqueueOutboundChannelAdapterBuilder $outboundChannelAdapterBuilder)
    {
        $this->inboundChannelAdapter = $inboundChannelAdapterBuilder;
        $this->outboundChannelAdapter = $outboundChannelAdapterBuilder;

        $this->withHeaderMapping('*');
    }

    public function getInboundChannelAdapter(): EnqueueInboundChannelAdapterBuilder
    {
        return $this->inboundChannelAdapter;
    }

    public function getOutboundChannelAdapter(): EnqueueOutboundChannelAdapterBuilder
    {
        return $this->outboundChannelAdapter;
    }

    public function isPollable(): bool
    {
        return true;
    }

    public function isStreamingChannel(): bool
    {
        return false;
    }

    public function withHeaderMapping(string $headerMapper): static
    {
        $this->getInboundChannelAdapter()->withHeaderMapper($headerMapper);
        $this->getOutboundChannelAdapter()->withHeaderMapper($headerMapper);

        return $this;
    }

    public function getDefaultFinalFailureStrategy(): FinalFailureStrategy
    {
        return FinalFailureStrategy::RESEND;
    }

    public function getFinalFailureStrategy(): FinalFailureStrategy
    {
        return $this->getInboundChannelAdapter()->getFinalFailureStrategy();
    }

    public function withFinalFailureStrategy(FinalFailureStrategy $finalFailureStrategy): static
    {
        $this->getInboundChannelAdapter()->withFinalFailureStrategy($finalFailureStrategy);

        return $this;
    }

    public function withReceiveTimeout(int $timeoutInMilliseconds): static
    {
        $this->getInboundChannelAdapter()->withReceiveTimeout($timeoutInMilliseconds);

        return $this;
    }

    public function withDefaultTimeToLive(int $timeInMilliseconds): static
    {
        $this->getOutboundChannelAdapter()->withDefaultTimeToLive($timeInMilliseconds);

        return $this;
    }

    public function withDefaultDeliveryDelay(int $timeInMilliseconds): static
    {
        $this->getOutboundChannelAdapter()->withDefaultDeliveryDelay($timeInMilliseconds);

        return $this;
    }

    public function withDefaultConversionMediaType(string $mediaType): static
    {
        $this->getOutboundChannelAdapter()->withDefaultConversionMediaType($mediaType);

        return $this;
    }

    public function withAutoDeclare(bool $autoDeclare): static
    {
        $this->getInboundChannelAdapter()->withDeclareOnStartup($autoDeclare);
        $this->getOutboundChannelAdapter()->withAutoDeclareOnSend($autoDeclare);

        return $this;
    }

    public function getConversionMediaType(): ?MediaType
    {
        return $this->getOutboundChannelAdapter()->getDefaultConversionMediaType();
    }

    public function getMessageChannelName(): string
    {
        return $this->getInboundChannelAdapter()->getMessageChannelName();
    }

    public function getHeaderMapper(): HeaderMapper
    {
        /** Header Mappers are the same for inbound and outbound in case of Message Channel */
        return $this->getOutboundChannelAdapter()->getHeaderMapper();
    }

    public function compile(MessagingContainerBuilder $builder): Definition
    {
        if ($this instanceof TimeToLiveMessageChannelBuilder && ! $this->supportsTimeToLive() && ($this->outboundChannelAdapter->getDefaultTimeToLive() ?? 0) !== 0) {
            throw ConfigurationException::create("Message channel `{$this->getMessageChannelName()}` has a default time to live, set with withDefaultTimeToLive(), but it does not expire messages, so a message would stay in the channel until it is handled. Remove withDefaultTimeToLive() from the channel, or use a message channel that expires messages. To have old messages dropped anyway, limit at the broker how long it keeps them.", HandlerAttributeErrorCode::DefaultTimeToLiveOnChannelThatDoesNotExpire);
        }

        $serviceConfiguration = $builder->getServiceConfiguration();
        if (! $this->getConversionMediaType() && $serviceConfiguration->defaultSerializationMediaType) {
            $this->withDefaultConversionMediaType($serviceConfiguration->defaultSerializationMediaType);
        }
        return new Definition(EnqueueMessageChannel::class, [
            $this->inboundChannelAdapter->compile($builder),
            $this->outboundChannelAdapter->compile($builder),
            $this->supportsBatchMessages(),
        ]);
    }

    public function isBatchPublishingEnabled(): bool
    {
        return $this->supportsBatchMessages();
    }

    protected function supportsBatchMessages(): bool
    {
        return false;
    }
}
