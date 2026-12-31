<?php

declare(strict_types=1);

namespace Ecotone\Messaging\Endpoint\PollingConsumer;

/**
 * licence Apache-2.0
 */
final class PollsInCycle
{
    private function __construct(public readonly int $number)
    {
    }

    public static function ofChannel(string $channelName, ChannelsInCycle $channelsInCycle, PollTurn $pollTurn): self
    {
        return new self($channelsInCycle->numberFor($channelName) * $pollTurn->numberOfTurns());
    }

    public static function ofDrainedAdapter(PollTurn $pollTurn): self
    {
        return new self($pollTurn->numberOfTurns());
    }

    public static function ofInboundAdapter(): self
    {
        return new self(1);
    }
}
