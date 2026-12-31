<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\PollableChannel\InMemory;

use Ecotone\Api\ExtensionObject\FinalFailureStrategy;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Api\Messaging\MessageHeaders;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;

/**
 * licence Apache-2.0
 */
final class InMemoryQueueReceivedMessageInterceptor extends AbstractChannelInterceptor
{
    public function __construct(private FinalFailureStrategy $finalFailureStrategy, private bool $isAutoAcked)
    {
    }

    public function postReceive(Message $message, MessageChannel $messageChannel): ?Message
    {
        if ($message->getHeaders()->containsKey(MessageHeaders::CONSUMER_ACK_HEADER_LOCATION)) {
            return $message;
        }

        return InMemoryAcknowledgeCallback::attachedTo(
            message: $message,
            queueChannel: $messageChannel,
            failureStrategy: $this->finalFailureStrategy,
            isAutoAcked: $this->isAutoAcked,
        );
    }
}
