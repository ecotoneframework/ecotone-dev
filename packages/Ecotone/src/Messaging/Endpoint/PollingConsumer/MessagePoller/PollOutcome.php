<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer\MessagePoller;

use Ecotone\Api\Messaging\Message;

/**
 * licence Apache-2.0
 */
final class PollOutcome
{
    private function __construct(public readonly ?Message $message, public readonly bool $mayHaveLeftMessages)
    {
    }

    public static function received(?Message $message): self
    {
        return new self(message: $message, mayHaveLeftMessages: false);
    }

    public static function nothingReceivedButMessagesMayBeLeft(): self
    {
        return new self(message: null, mayHaveLeftMessages: true);
    }
}
