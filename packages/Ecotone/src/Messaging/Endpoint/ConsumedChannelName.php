<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint;

use Ecotone\Api\Messaging\Message;
use Ecotone\Api\Messaging\MessageHeaders;

/**
 * licence Apache-2.0
 */
final class ConsumedChannelName
{
    public static function of(Message $message): string
    {
        foreach ([MessageHeaders::POLLED_CHANNEL_NAME, MessageHeaders::INBOUND_REQUEST_CHANNEL] as $header) {
            if ($message->getHeaders()->containsKey($header)) {
                return $message->getHeaders()->get($header);
            }
        }

        return 'unknown';
    }
}
