<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\DynamicChannel;

use Ecotone\Api\ErrorCode\MessagingErrorCode;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Api\Messaging\PollableChannel;
use Ecotone\Messaging\Handler\ChannelResolver;
use Ecotone\Messaging\Support\InvalidArgumentException;

/**
 * licence Apache-2.0
 */
final class InternalChannelResolver implements ChannelResolver
{
    /**
     * @param array<array{channel: MessageChannel, name: string}> $internalChannels
     */
    public function __construct(
        private ChannelResolver $channelResolver,
        private array $internalChannels,
    ) {
    }

    public function resolve(MessageChannel|string $channelName): PollableChannel
    {
        foreach ($this->internalChannels as $internalChannel) {
            if ($internalChannel['name'] === $channelName) {
                if (! $internalChannel['channel'] instanceof PollableChannel) {
                    throw InvalidArgumentException::create("Dynamic Message Channels can only be used together with Pollable Channels. Internal channel {$channelName} is not pollable", code: MessagingErrorCode::DynamicChannelInternalChannelNotPollable);
                }

                return $internalChannel['channel'];
            }
        }

        $messageChannel = $this->channelResolver->resolve($channelName);
        if (! $messageChannel instanceof PollableChannel) {
            throw InvalidArgumentException::create("Dynamic Message Channels can only be used together with Pollable Channels. Channel {$channelName} is not pollable", code: MessagingErrorCode::DynamicChannelNotPollable);
        }

        return $messageChannel;
    }

    public function hasChannelWithName(string $channelName): bool
    {
        foreach ($this->internalChannels as $internalChannel) {
            if ($internalChannel['name'] === $channelName) {
                return true;
            }
        }

        return $this->channelResolver->hasChannelWithName($channelName);
    }

}
