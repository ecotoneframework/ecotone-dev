<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Channel;

use Ecotone\Api\Messaging\Message;

/**
 * licence Apache-2.0
 * @internal
 */
class PriorityQueueChannel extends QueueChannel
{
    protected function store(Message $message): void
    {
        $priority = MessagePriority::of($message);
        $position = count($this->queue);
        while ($position > 0 && MessagePriority::of($this->queue[$position - 1]) < $priority) {
            $position--;
        }

        array_splice($this->queue, $position, 0, [$message]);
    }
}
