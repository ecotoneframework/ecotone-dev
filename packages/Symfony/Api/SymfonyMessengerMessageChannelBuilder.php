<?php

declare(strict_types=1);

namespace Ecotone\Api\Symfony;

use Ecotone\Api\ExtensionObject\DelayedMessageChannelBuilder;
use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\ExtensionObject\MessageChannelBuilder;
use Ecotone\Api\ExtensionObject\TimeToLiveMessageChannelBuilder;
use Ecotone\Api\Messaging\MessageBuilder;
use Ecotone\Api\Scheduling\Duration;
use Ecotone\Api\Symfony\ErrorCode\SymfonyErrorCode;
use Ecotone\Messaging\Channel\ChannelConsumedOneMessageAtATime;
use Ecotone\Messaging\Channel\FinalFailureStrategyChannelBuilder;
use Ecotone\Messaging\Channel\TransportTypedMessageChannelBuilder;
use Ecotone\Messaging\Config\Container\Definition;
use Ecotone\Messaging\Config\Container\MessagingContainerBuilder;
use Ecotone\Messaging\Config\Container\Reference;
use Ecotone\Messaging\Conversion\ConversionService;
use Ecotone\Messaging\MessageConverter\DefaultHeaderMapper;
use Ecotone\Messaging\MessageConverter\HeaderMapper;
use Ecotone\Messaging\Support\Assert;
use Ecotone\SymfonyBundle\Messenger\SymfonyAcknowledgementCallback;
use Ecotone\SymfonyBundle\Messenger\SymfonyMessageConverter;
use Ecotone\SymfonyBundle\Messenger\SymfonyMessengerMessageChannel;

/**
 * licence Apache-2.0
 */
final class SymfonyMessengerMessageChannelBuilder implements MessageChannelBuilder, FinalFailureStrategyChannelBuilder, DelayedMessageChannelBuilder, TimeToLiveMessageChannelBuilder, ChannelConsumedOneMessageAtATime, TransportTypedMessageChannelBuilder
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

    private const TRANSPORT_SERVICE_PREFIX = 'messenger.transport.';

    private HeaderMapper $headerMapper;

    private string $acknowledgeMode = SymfonyAcknowledgementCallback::AUTO_ACK;

    private FinalFailureStrategy $finalFailureStrategy = FinalFailureStrategy::RESEND;

    private function __construct(private string $transportName)
    {
        $this->withHeaderMapping('*');
    }

    public static function create(string $transportName): self
    {
        return new self($transportName);
    }

    public function getMessageChannelName(): string
    {
        return $this->transportName;
    }

    public function transportType(): string
    {
        return 'symfony_messenger';
    }

    public function isPollable(): bool
    {
        return true;
    }

    public function whyItsConsumerHandlesOneMessageAtATime(): array
    {
        return [
            'reason' => "it consumes Symfony Messenger channel `{$this->transportName}`, whose transport Symfony keeps one connection of for the whole process: every coroutine would read from that one connection at the same time, which stops the process or mixes their transactions.",
            'wayToHandleMoreAtOnce' => 'start more processes of this consumer, or move its handlers to a channel Ecotone connects to itself (DbalBackedMessageChannelBuilder with a connection registered from a DSN, AmqpBackedMessageChannelBuilder, RedisBackedMessageChannelBuilder or SqsBackedMessageChannelBuilder) and consume that channel on coroutines.',
        ];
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
        Assert::isTrue($finalFailureStrategy !== FinalFailureStrategy::RELEASE, 'Symfony Messenger does not support message release', code: SymfonyErrorCode::MessengerDoesNotSupportMessageRelease, configurationException: true);

        $this->finalFailureStrategy = $finalFailureStrategy;

        return $this;
    }

    public function compile(MessagingContainerBuilder $builder): Definition
    {
        return new Definition(
            SymfonyMessengerMessageChannel::class,
            [
                new Reference($this->getTransportServiceName()),
                new Definition(SymfonyMessageConverter::class, [
                    $this->headerMapper,
                    $this->acknowledgeMode,
                    new Reference(ConversionService::REFERENCE_NAME),
                    new Reference(MessageBuilder::class),
                    $this->finalFailureStrategy,
                ]),
            ]
        );
    }

    public function isStreamingChannel(): bool
    {
        return false;
    }

    private function getTransportServiceName(): string
    {
        return self::TRANSPORT_SERVICE_PREFIX . $this->transportName;
    }
}
