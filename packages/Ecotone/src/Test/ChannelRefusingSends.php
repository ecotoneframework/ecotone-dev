<?php

declare(strict_types=1);

namespace Ecotone\Test;

use Ecotone\Api\Messaging\Message;
use Ecotone\Messaging\Channel\QueueChannel;
use Ecotone\Messaging\Config\Container\Definition;
use RuntimeException;

/**
 * licence Apache-2.0
 */
final class ChannelRefusingSends extends QueueChannel
{
    private function __construct(private readonly string $channelName, private int $refusedSends)
    {
        parent::__construct($channelName);
    }

    public static function forFirst(int $refusedSends, string $channelName): self
    {
        return new self($channelName, $refusedSends);
    }

    public static function always(string $channelName): self
    {
        return new self($channelName, PHP_INT_MAX);
    }

    public function send(Message $message): void
    {
        if ($this->refusedSends > 0) {
            $this->refusedSends--;

            throw new RuntimeException('Broker refused the message');
        }

        parent::send($message);
    }

    public function getDefinition(): Definition
    {
        return new Definition(self::class, [$this->refusedSends, $this->channelName], 'forFirst');
    }
}
