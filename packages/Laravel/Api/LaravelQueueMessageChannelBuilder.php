<?php

declare(strict_types=1);

namespace Ecotone\Api\Laravel;

use Ecotone\Api\ExtensionObject\DelayedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\MediaType;
use Ecotone\Api\ExtensionObject\TimeToLiveMessageChannelBuilder;
use Ecotone\Api\Laravel\ErrorCode\LaravelErrorCode;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Laravel\Queue\LaravelQueueAcknowledgementCallback;
use Ecotone\Laravel\Queue\LaravelQueueMessageChannel;
use Ecotone\Messaging\Channel\ChannelConsumedOneMessageAtATime;
use Ecotone\Messaging\Channel\FinalFailureStrategyChannelBuilder;
use Ecotone\Messaging\Channel\MessageChannelWithSerializationBuilder;
use Ecotone\Messaging\Channel\PollableChannel\Serialization\OutboundMessageConverter;
use Ecotone\Messaging\Channel\TransportTypedMessageChannelBuilder;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\MessageConverter\DefaultHeaderMapper;
use Ecotone\Messaging\MessageConverter\HeaderMapper;
use Ecotone\Messaging\Support\Assert;
use Illuminate\Support\Facades\Config;

/**
 * licence Apache-2.0
 */
final class LaravelQueueMessageChannelBuilder implements MessageChannelWithSerializationBuilder, FinalFailureStrategyChannelBuilder, DelayedMessageChannelBuilder, TimeToLiveMessageChannelBuilder, ChannelConsumedOneMessageAtATime, TransportTypedMessageChannelBuilder
{
    public function supportsDelayedMessages(): bool
    {
        return true;
    }

    public function supportsTimeToLive(): bool
    {
        return false;
    }

    public function maximumDelay(): ?Duration
    {
        return null;
    }

    private HeaderMapper $headerMapper;

    private function __construct(
        private string $connectionName,
        private string $queueName,
        private string $acknowledgeMode = LaravelQueueAcknowledgementCallback::AUTO_ACK,
        private ?MediaType $defaultOutboundConversionMediaType = null,
        private FinalFailureStrategy $finalFailureStrategy = FinalFailureStrategy::RESEND
    ) {
        $this->withHeaderMapping('*');
    }

    public static function create(
        string $queueName,
        ?string $connectionName = null,
    ): self {
        return new self(
            $connectionName ?? Config::get('queue.default'),
            $queueName
        );
    }

    public function getMessageChannelName(): string
    {
        return $this->queueName;
    }

    public function transportType(): string
    {
        return 'laravel_queue';
    }

    public function isPollable(): bool
    {
        return true;
    }

    /**
     * @return static
     */
    public function withHeaderMapping(string $headerMapper): self
    {
        $headerMapper = explode(',', $headerMapper);
        $this->headerMapper = DefaultHeaderMapper::createWith($headerMapper, $headerMapper);

        return $this;
    }

    public function withDefaultOutboundConversionMediaType(MediaType $mediaType): self
    {
        $this->defaultOutboundConversionMediaType = $mediaType;

        return $this;
    }

    public function getFinalFailureStrategy(): FinalFailureStrategy
    {
        return $this->finalFailureStrategy;
    }

    public function getDefaultFinalFailureStrategy(): FinalFailureStrategy
    {
        return FinalFailureStrategy::RESEND;
    }

    public function withFinalFailureStrategy(FinalFailureStrategy $finalFailureStrategy): self
    {
        Assert::isTrue($finalFailureStrategy !== FinalFailureStrategy::RELEASE, 'Laravel Queue does not support message release', code: LaravelErrorCode::QueueDoesNotSupportMessageRelease, configurationException: true);

        $this->finalFailureStrategy = $finalFailureStrategy;

        return $this;
    }

    public function getConversionMediaType(): ?MediaType
    {
        return $this->defaultOutboundConversionMediaType;
    }

    public function getHeaderMapper(): HeaderMapper
    {
        return $this->headerMapper;
    }

    public function isStreamingChannel(): bool
    {
        return false;
    }

    public function whyItsConsumerHandlesOneMessageAtATime(): array
    {
        return [
            'reason' => "it consumes Laravel queue channel `{$this->queueName}`, whose connection `{$this->connectionName}` Laravel keeps one of for the whole process: every coroutine would read from that one connection at the same time, which stops the process or mixes their transactions.",
            'wayToHandleMoreAtOnce' => 'start more processes of this consumer, or move its handlers to a channel Ecotone connects to itself (DbalBackedMessageChannelBuilder with a connection registered from a DSN, AmqpBackedMessageChannelBuilder, RedisBackedMessageChannelBuilder or SqsBackedMessageChannelBuilder) and consume that channel on coroutines.',
        ];
    }

    public function compile(MessagingContainerBuilder $builder): Definition
    {
        return new Definition(
            LaravelQueueMessageChannel::class,
            [
                new Reference('queue'),
                $this->connectionName,
                $this->queueName,
                $this->acknowledgeMode,
                new Definition(OutboundMessageConverter::class, [
                    $this->headerMapper->getDefinition(),
                    new Reference(MessageBuilder::class),
                    $this->defaultOutboundConversionMediaType?->getDefinition(),
                ]),
                new Reference(ConversionService::REFERENCE_NAME),
                new Reference(MessageBuilder::class),
                $this->finalFailureStrategy,
            ]
        );
    }
}
