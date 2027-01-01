<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel\PollableChannel\Serialization;

use Ecotone\Api\Messaging\BatchMessage;
use Ecotone\Api\Messaging\ErrorMessage;
use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageChannel;
use Ecotone\Messaging\Channel\AbstractChannelInterceptor;

/**
 * licence Apache-2.0
 */
final class BatchEntriesChannelInterceptor extends AbstractChannelInterceptor
{
    public function __construct(private BatchEntriesWithHeadersOfBatch $batchEntries)
    {
    }

    public function preSend(Message $message, MessageChannel $messageChannel): ?Message
    {
        $payload = $message->getPayload();

        return $payload instanceof BatchMessage && ! $message instanceof ErrorMessage ? $this->batchEntries->of($message, $payload) : $message;
    }
}
