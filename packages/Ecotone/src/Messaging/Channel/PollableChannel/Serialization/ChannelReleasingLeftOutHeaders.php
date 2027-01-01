<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\PollableChannel\Serialization;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\BatchSupportingMessageChannel;

/**
 * licence Apache-2.0
 */
final class ChannelReleasingLeftOutHeaders implements MessageChannel
{
    private function __construct(private readonly MessageChannel $messageChannel)
    {
    }

    public static function unlessDeliveriesAreHandedBackBy(MessageChannel $messageChannel): MessageChannel
    {
        return $messageChannel instanceof ChannelPassingLeftOutHeaders || ($messageChannel instanceof BatchSupportingMessageChannel && $messageChannel->supportsBatchMessages())
            ? $messageChannel
            : new self($messageChannel);
    }

    public function send(Message $message): void
    {
        $this->messageChannel->send(MessageWithLeftOutHeaders::withoutLeftOutHeaders($message));
    }

    public function __toString(): string
    {
        return (string) $this->messageChannel;
    }
}
