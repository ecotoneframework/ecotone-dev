<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

use Ecotone\Api\Messaging\Message;

/**
 * licence Apache-2.0
 */
final class NoHeadersOfReceivedMessage implements HeadersOfReceivedMessage
{
    public function addedTo(Message $message): array
    {
        return [];
    }
}
